<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * EMALL-01 (ecosystem audit): the legal pages linked to /contact, /policy and /terms, which do not exist. The links now
 * name the real pages, and the old addresses (and the ones people type) send the visitor on for good.
 */
class LegalLinksTest extends TestCase
{
    use RefreshDatabase;

    public function test_links_inside_the_legal_pages_lead_to_pages_that_open(): void
    {
        foreach (['/privacy-policy', '/terms-of-service', '/cookies'] as $page) {
            preg_match_all('/href="(\/[a-z\-\/]*)"/', (string) $this->get($page)->assertOk()->getContent(), $found);

            foreach (array_unique($found[1]) as $path) {
                $this->assertSame(200, $this->get($path)->getStatusCode(), "{$page} links to {$path}, which does not open.");
            }
        }
    }

    public function test_the_old_and_typed_addresses_send_the_visitor_to_the_real_page(): void
    {
        $this->get('/policy')->assertStatus(301)->assertRedirect('/privacy-policy');
        $this->get('/privacy')->assertStatus(301)->assertRedirect('/privacy-policy');
        $this->get('/terms')->assertStatus(301)->assertRedirect('/terms-of-service');
        $this->get('/contact')->assertStatus(301)->assertRedirect('/help/contact');
        $this->get('/support')->assertStatus(301)->assertRedirect('/help');
    }
}
