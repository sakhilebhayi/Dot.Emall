<?php

namespace Tests\Feature;

use App\Http\Controllers\ProductController;
use App\Support\Status;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** EA-6: the repository's own gates and the quality fixes that a test can hold in place. */
class Ea6QualityTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_repository_carries_its_ci_gates_dependabot_and_a_phpstan_baseline(): void
    {
        $ci = file_get_contents(base_path('.github/workflows/ci.yml'));

        $this->assertStringContainsString('./vendor/bin/pint --test', $ci);
        $this->assertStringContainsString('vendor/bin/phpstan analyse', $ci);
        $this->assertStringContainsString('composer audit --locked', $ci);
        $this->assertStringContainsString('npm audit --omit=dev', $ci);
        $this->assertMatchesRegularExpression('/^permissions:\s*\n\s+contents: read/m', $ci);
        $this->assertStringContainsString("cancel-in-progress: \${{ github.event_name == 'pull_request' }}", $ci);

        $this->assertFileExists(base_path('.github/dependabot.yml'));
        $this->assertFileExists(base_path('phpstan-baseline.neon'));
        $this->assertStringContainsString('phpstan-baseline.neon', file_get_contents(base_path('phpstan.neon.dist')));
        $this->assertFileExists(base_path('SECURITY.md'));
        $this->assertFileExists(public_path('.well-known/security.txt'));
    }

    public function test_logs_rotate_and_stay_quiet_by_default_in_production(): void
    {
        $this->assertSame('daily', explode(',', (string) env('LOG_STACK', 'daily'))[0]);
        $this->assertStringContainsString("'warning'", file_get_contents(config_path('logging.php')));
    }

    public function test_the_suite_has_the_memory_it_needs(): void
    {
        $this->assertStringContainsString('name="memory_limit"', file_get_contents(base_path('phpunit.xml')));
    }

    public function test_pages_may_not_be_framed_by_anyone(): void
    {
        $policy = (string) $this->get('/')->headers->get('Content-Security-Policy');

        $this->assertStringContainsString("frame-ancestors 'none'", $policy);
    }

    public function test_a_status_has_one_label_and_the_dead_code_is_gone(): void
    {
        $this->assertSame('Ready for collection', Status::ORDER['ready_for_collection'][0]);
        $this->assertFalse(method_exists(ProductController::class, 'whereNameContains'));
    }

    public function test_the_readme_names_the_real_host_and_the_docs_say_what_production_runs(): void
    {
        $this->assertStringNotContainsString('emall.infodot.app', file_get_contents(base_path('README.md')));
        $this->assertStringContainsString('Production runs on **SQLite**', file_get_contents(base_path('docs/deployment.md')));
    }

    public function test_lazy_loading_is_reported_outside_production(): void
    {
        $this->assertTrue(Model::preventsLazyLoading());
    }
}
