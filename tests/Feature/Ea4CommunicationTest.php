<?php

namespace Tests\Feature;

use App\Livewire\NotificationBell;
use App\Models\User;
use App\Notifications\CommerceNotification;
use App\Notifications\EmallNotification;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

/** EA-4: notices are queued and retried, the bell leads somewhere, there is a full list, read ones are pruned, and mail says how it leaves. */
class Ea4CommunicationTest extends TestCase
{
    use RefreshDatabase;

    private function note(User $user, array $data, ?string $readAt = null): DatabaseNotification
    {
        return DatabaseNotification::query()->create([
            'id' => (string) Str::uuid(), 'type' => 'x', 'notifiable_type' => $user->getMorphClass(), 'notifiable_id' => $user->id,
            'data' => $data, 'read_at' => $readAt, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_every_notice_is_queued_after_commit_with_retries(): void
    {
        $notice = new CommerceNotification('order_paid', 1);

        $this->assertInstanceOf(ShouldQueue::class, $notice);
        $this->assertInstanceOf(ShouldQueueAfterCommit::class, $notice);
        $this->assertSame(4, $notice->tries);
        $this->assertSame([60, 300, 900], $notice->backoff());
        $this->assertTrue(is_subclass_of(CommerceNotification::class, EmallNotification::class));
    }

    public function test_mail_has_a_timeout_and_one_sender_fallback(): void
    {
        $this->assertSame(10, config('mail.mailers.smtp.timeout'));
        $this->assertStringEndsWith('@infodot.co.za', (string) config('mail.from.address'));
    }

    public function test_the_bell_opens_the_notices_own_page_and_never_a_foreign_one(): void
    {
        $user = User::factory()->create();
        $ours = $this->note($user, ['title' => 'A', 'message' => 'a', 'url' => '/orders/5']);
        $foreign = $this->note($user, ['title' => 'B', 'message' => 'b', 'url' => 'https://evil.example/phish']);
        $protocolRelative = $this->note($user, ['title' => 'C', 'message' => 'c', 'url' => '//evil.example/x']);

        Livewire::actingAs($user)->test(NotificationBell::class)->call('markAsRead', $ours->id)->assertRedirect('/orders/5');
        $this->assertNotNull($ours->fresh()->read_at);

        Livewire::actingAs($user)->test(NotificationBell::class)->call('markAsRead', $foreign->id)->assertNoRedirect();
        Livewire::actingAs($user)->test(NotificationBell::class)->call('markAsRead', $protocolRelative->id)->assertNoRedirect();
        $this->assertNotNull($foreign->fresh()->read_at, 'it is still marked read');
    }

    public function test_the_full_page_lists_only_my_notices_with_a_link_and_marks_all_read(): void
    {
        $me = User::factory()->create();
        $other = User::factory()->create();
        $this->note($me, ['title' => 'My shipped order', 'message' => 'on its way', 'url' => '/orders/9', 'action' => 'View tracking']);
        $this->note($other, ['title' => 'Somebody else', 'message' => 'private']);

        $this->actingAs($me)->get('/notifications')->assertOk()->assertSee('My shipped order')->assertSee('View tracking')->assertDontSee('Somebody else');

        $this->actingAs($me)->post('/notifications/read-all')->assertRedirect();
        $this->assertSame(0, $me->unreadNotifications()->count());
    }

    public function test_read_notices_past_the_keep_period_are_pruned_and_unread_ones_only_after_a_year(): void
    {
        $user = User::factory()->create();
        $old = $this->note($user, ['title' => 'old'], now()->subDays(120)->toDateTimeString());
        $recent = $this->note($user, ['title' => 'recent'], now()->subDays(5)->toDateTimeString());
        $unread = $this->note($user, ['title' => 'unread']);
        $unread->forceFill(['created_at' => now()->subDays(200)])->save();
        $ancient = $this->note($user, ['title' => 'ancient unread']);
        $ancient->forceFill(['created_at' => now()->subDays(400)])->save();

        $this->artisan('emall:notifications:prune')->assertExitCode(0);

        $this->assertNull($old->fresh());
        $this->assertNotNull($recent->fresh());
        $this->assertNotNull($unread->fresh(), 'an unread notice under a year old is kept');
        $this->assertNull($ancient->fresh(), 'EA-8 E-6: one unread for over a year goes');
    }

    public function test_the_mail_check_fails_in_production_when_mail_goes_nowhere(): void
    {
        config(['mail.default' => 'log']);
        $this->app->detectEnvironment(fn () => 'production');

        $this->artisan('emall:mail-check')->assertExitCode(1);

        config(['mail.default' => 'smtp']);
        $this->artisan('emall:mail-check')->assertExitCode(0);
    }
}
