<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The Privacy Policy matches what the platform does (owner's approval, 2026-12-29). */
class PrivacyPolicyWordingTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_policy_says_what_is_kept_and_what_is_switched_off(): void
    {
        // No number of days while the clean-ups are paused (owner, 2026-12-29).
        $this->get(route('policy.show'))->assertOk()
            ->assertSee('What you look at and search for:', false)
            ->assertSee('Guest orders:', false)
            ->assertSee('It does not use an outside AI provider.', false)
            ->assertSee('An account cannot be deleted while an order', false)
            ->assertSee('card details go to Paystack only', false)
            ->assertDontSee('salted hash');

        $this->assertDoesNotMatchRegularExpression('/\d+ (days|months|years)/', (string) file_get_contents(resource_path('markdown/policy.md')));
    }
}
