<?php

namespace Tests\Feature;

use App\Enums\ReturnStatus;
use App\Models\ReturnRequest;
use App\Models\User;
use App\Services\Seller\SellerParcels;
use App\Support\EssentialCron;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\PendingCommand;
use Tests\Concerns\BuildsCommerce;
use Tests\Concerns\BuildsMarketplace;
use Tests\Concerns\BuildsPayments;
use Tests\Concerns\BuildsSellerDesk;
use Tests\TestCase;

/**
 * Digital office O5: each company linked to InfoDot gets one complete report of what waits in its Dot.Emall shop (parcels to ship with
 * their post-by day, returns waiting for the seller's answer) with its card figures, for the store's owner. No buyer is named.
 */
class ReportActivityToInfoDotTest extends TestCase
{
    use BuildsCommerce;
    use BuildsMarketplace;
    use BuildsPayments;
    use BuildsSellerDesk;
    use RefreshDatabase;

    private const HUB = 'https://hub.test';

    private const COMPANY = '88888888-8888-4888-8888-888888888888';

    private const SELLER = '99999999-9999-4999-8999-999999999999';

    /** @var list<array<string, mixed>> */
    private array $reports = [];

    private bool $hubDown = false;

    protected function setUp(): void
    {
        parent::setUp();
        config(['dotconnect.enabled' => true, 'dotconnect.platform' => 'emall', 'dotconnect.hub' => self::HUB, 'dotconnect.secret' => Str::random(40)]);
    }

    /** Runs the report against a fake InfoDot. Faked here, not in setUp: the checkout fixtures swap in their own HTTP fake. */
    private function report(): PendingCommand
    {
        Http::fake([self::HUB.'/api/connect/v1/activity' => function (Request $request) {
            if ($this->hubDown) {
                return Http::response(null, 500);
            }
            $this->reports[] = $request->data();

            return Http::response(['saved' => count($request['items'])]);
        }]);

        return $this->artisan('emall:report-activity');
    }

    /** A seller whose store belongs to the linked company. */
    private function companySeller(): array
    {
        [$seller, $kettle] = $this->shippingSeller();
        $seller->forceFill(['infodot_user_uuid' => self::SELLER])->save();
        $company = $seller->personalTeam();
        $company->forceFill(['personal_team' => false, 'infodot_team_uuid' => self::COMPANY])->save();
        $seller->store->forceFill(['team_id' => $company->id])->save();

        return [$seller->fresh(), $kettle, $company];
    }

    public function test_parcels_to_ship_and_returns_to_answer_go_to_the_stores_owner_without_naming_a_buyer(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-01 09:00:00'));
        [$seller, $kettle] = $this->companySeller();
        [, $late, , $buyer] = $this->paidParcel($kettle);
        [$returned, , $line, $returner] = $this->paidParcel($kettle);
        $this->shipAndDeliver($returned);
        $ask = $this->returnFor($line, $returner);

        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));
        [, $fresh] = $this->paidParcel($kettle);
        ReturnRequest::factory()->create(['seller_id' => $seller->id, 'status' => ReturnStatus::Approved]);

        $this->report()->assertSuccessful();

        $this->assertCount(1, $this->reports);
        $report = $this->reports[0];
        $this->assertSame([self::COMPANY, true], [$report['company'], $report['complete']]);

        $items = collect($report['items'])->keyBy('id');
        $this->assertEqualsCanonicalizing(['parcel-'.$late->id, 'parcel-'.$fresh->id, 'return-'.$ask->id], $items->keys()->all(),
            'Not the delivered parcel or the return already approved');

        $old = $items['parcel-'.$late->id];
        $this->assertSame(['overdue', 'high', 'person', self::SELLER], [$old['kind'], $old['priority'], $old['audience'], $old['person']]);
        $this->assertSame('Ship order '.$late->order->reference(), $old['title']);
        $this->assertStringEndsWith(', now late', $old['what']);

        $shipBy = app(SellerParcels::class)->shipBy($fresh->fresh());
        $new = $items['parcel-'.$fresh->id];
        $this->assertSame($shipBy->toDateString(), $new['due']);
        $this->assertContains($new['kind'], ['due_today', 'due_soon']);

        $answer = $items['return-'.$ask->id];
        $this->assertSame(['person', self::SELLER, $ask->respond_by->toDateString()], [$answer['audience'], $answer['person'], $answer['due']]);
        $this->assertStringStartsWith('Return to answer: Ledger Test Kettle', $answer['title']);
        $this->assertSame('parcel-'.$late->id, $report['items'][0]['id'], 'A parcel that should already have gone comes first');

        $wire = json_encode($report);
        foreach ([$buyer, $returner] as $person) {
            $this->assertStringNotContainsString($person->name, $wire, 'No buyer is named');
            $this->assertStringNotContainsString($person->email, $wire, 'No buyer is named');
        }

        $figures = collect($report['summary'])->keyBy('label');
        $this->assertSame([2, 1], [$figures['To ship']['count'], $figures['Returns to answer']['count']]);
    }

    public function test_a_company_without_a_shop_still_reports_and_another_companys_shop_is_left_out(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00:00'));
        [, $kettle] = $this->shippingSeller();
        $this->paidParcel($kettle);

        $owner = User::factory()->withPersonalTeam()->create();
        $owner->personalTeam()->forceFill(['personal_team' => false, 'infodot_team_uuid' => self::COMPANY])->save();

        $this->report()->assertSuccessful();
        $this->assertCount(1, $this->reports, 'Only the linked company is reported');
        $this->assertSame([], $this->reports[0]['items']);
        $this->assertSame([0, 0, 0, 0], collect($this->reports[0]['summary'])->pluck('count')->all());
    }

    public function test_nothing_is_sent_while_connect_is_off_and_an_unreachable_hub_does_not_fail_the_run(): void
    {
        $this->companySeller();

        config(['dotconnect.enabled' => false]);
        $this->report()->assertSuccessful();
        $this->assertSame([], $this->reports);

        config(['dotconnect.enabled' => true]);
        $this->hubDown = true;
        $this->report()->expectsOutputToContain('1 not reached')->assertSuccessful();
    }

    public function test_the_report_runs_hourly_and_keeps_running_under_essential_only_cron(): void
    {
        config(['dot_cron.essential_only' => true]);
        $schedule = app(Schedule::class);
        EssentialCron::apply($schedule);

        $event = collect($schedule->events())->first(fn ($e) => str_contains((string) $e->command, 'emall:report-activity'));
        $this->assertNotNull($event, 'emall:report-activity is scheduled');
        $this->assertSame('21 * * * *', $event->expression);
        $this->assertTrue($event->filtersPass($this->app), 'It keeps running under essential-only');
    }
}
