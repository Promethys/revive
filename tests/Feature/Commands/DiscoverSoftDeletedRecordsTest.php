<?php

namespace Promethys\Revive\Tests\Feature\Commands;

use Filament\Panel;
use Illuminate\Support\Collection;
use Promethys\Revive\Models\RecycleBinItem;
use Promethys\Revive\RevivePlugin;
use Promethys\Revive\Tests\TestCase;
use Promethys\Revive\Tests\Traits\InteractsWithPanel;
use Workbench\App\Models\Post;
use Workbench\App\Models\User;
use Workbench\Database\Factories\PostFactory;
use Workbench\Database\Factories\TeamFactory;
use Workbench\Database\Factories\UserFactory;

class DiscoverSoftDeletedRecordsTest extends TestCase
{
    use InteractsWithPanel;

    // Point the command's model discovery at the workbench models. The namespace
    // is resolved to its directory via Composer's PSR-4 map (Workbench\App\ ->
    // workbench/app), so no app path override is needed.
    protected function discoverWorkbenchModels(string | array $namespace = 'Workbench\\App\\Models\\'): void
    {
        $this->registerPanelWithPlugin(
            RevivePlugin::make()->modelsNamespace($namespace)
        );
    }

    // Soft-delete while bypassing the Recyclable hook, to mimic records that were
    // trashed before the plugin was installed (no RecycleBinItem tracking them).
    protected function softDeleteWithoutTracking(Collection $models): void
    {
        $models->each(fn ($model) => $model::withoutEvents(fn () => $model->delete()));
    }

    // --- Discovery (the core backfill behavior) ---

    public function test_it_warns_when_no_recyclable_models_are_found()
    {
        $this->discoverWorkbenchModels('Does\\Not\\Exist\\');

        $this->artisan('revive:discover-soft-deleted')
            ->expectsOutputToContain('No recyclable models found')
            ->assertFailed()
            ->run();
    }

    public function test_it_discovers_untracked_soft_deleted_records()
    {
        $this->discoverWorkbenchModels();

        $this->softDeleteWithoutTracking(PostFactory::new()->times(3)->create());

        $this->assertDatabaseCount('recycle_bin_items', 0);

        $this->artisan('revive:discover-soft-deleted')->assertSuccessful()->run();

        $this->assertDatabaseCount('recycle_bin_items', 3);
        $this->assertDatabaseHas('recycle_bin_items', ['model_type' => Post::class]);
    }

    public function test_it_resolves_the_default_panel_when_none_is_current()
    {
        // Register a default panel into the registry (so getDefaultPanel() can
        // find it) but leave no panel current, mimicking a real console run.
        filament()->registerPanel(
            Panel::make()
                ->default()
                ->id('discovery')
                ->plugins([
                    RevivePlugin::make()->modelsNamespace('Workbench\\App\\Models\\'),
                ])
        );
        filament()->setCurrentPanel(null);

        $this->softDeleteWithoutTracking(PostFactory::new()->times(2)->create());

        $this->artisan('revive:discover-soft-deleted')->assertSuccessful()->run();

        $this->assertDatabaseCount('recycle_bin_items', 2);
        $this->assertDatabaseHas('recycle_bin_items', ['model_type' => Post::class]);
    }

    public function test_it_does_not_recreate_already_tracked_records()
    {
        $this->discoverWorkbenchModels();

        PostFactory::new()->times(3)->create()->each->delete();

        $this->assertDatabaseCount('recycle_bin_items', 3);

        $this->artisan('revive:discover-soft-deleted')->assertSuccessful()->run();

        $this->assertDatabaseCount('recycle_bin_items', 3);
    }

    // --- Options ---

    public function test_dry_run_reports_counts_without_writing_to_the_database()
    {
        $this->discoverWorkbenchModels();

        $this->softDeleteWithoutTracking(PostFactory::new()->times(3)->create());

        $this->artisan('revive:discover-soft-deleted', ['--dry-run' => true])
            ->expectsOutputToContain('Dry run')
            ->assertSuccessful()
            ->run();

        $this->assertDatabaseCount('recycle_bin_items', 0);
    }

    public function test_the_model_option_limits_discovery_to_a_single_model()
    {
        $this->discoverWorkbenchModels();

        $this->softDeleteWithoutTracking(PostFactory::new()->times(2)->create());
        $this->softDeleteWithoutTracking(UserFactory::new()->times(2)->create());

        $this->artisan('revive:discover-soft-deleted', ['--model' => 'Post'])->assertSuccessful()->run();

        $this->assertDatabaseCount('recycle_bin_items', 2);
        $this->assertDatabaseHas('recycle_bin_items', ['model_type' => Post::class]);
        $this->assertDatabaseMissing('recycle_bin_items', ['model_type' => User::class]);
    }

    public function test_it_errors_when_the_model_option_does_not_match()
    {
        $this->discoverWorkbenchModels();

        $this->artisan('revive:discover-soft-deleted', ['--model' => 'NonExistentModel'])
            ->expectsOutputToContain("Model 'NonExistentModel' not found")
            ->assertFailed()
            ->run();
    }

    public function test_it_skips_models_that_do_not_use_soft_deletes()
    {
        $this->discoverWorkbenchModels();

        $this->artisan('revive:discover-soft-deleted')
            ->expectsOutputToContain("doesn't use SoftDeletes")
            ->assertSuccessful()
            ->run();
    }

    public function test_with_scope_option_stores_deleted_by_and_tenant_id()
    {
        $this->discoverWorkbenchModels();

        $author = UserFactory::new()->create();
        $team = TeamFactory::new()->create();
        $post = PostFactory::new()->create(['user_id' => $author->id]);
        $member = UserFactory::new()->create(['team_id' => $team->id]);
        $this->softDeleteWithoutTracking(collect([$post, $member]));

        $this->artisan('revive:discover-soft-deleted', ['--with-scope' => true])
            ->expectsOutputToContain('scoping information was')
            ->assertSuccessful()
            ->run();

        $this->assertDatabaseHas('recycle_bin_items', [
            'model_type' => Post::class,
            'model_id' => $post->id,
            'deleted_by' => $author->id,
            'tenant_id' => null,
        ]);
        $this->assertDatabaseHas('recycle_bin_items', [
            'model_type' => User::class,
            'model_id' => $member->id,
            'deleted_by' => null,
            'tenant_id' => $team->id,
        ]);
    }

    public function test_without_scope_option_deleted_by_and_tenant_id_stay_null()
    {
        $this->discoverWorkbenchModels();

        $author = UserFactory::new()->create();
        $team = TeamFactory::new()->create();
        $post = PostFactory::new()->create(['user_id' => $author->id]);
        $member = UserFactory::new()->create(['team_id' => $team->id]);
        $this->softDeleteWithoutTracking(collect([$post, $member]));

        $this->artisan('revive:discover-soft-deleted')->assertSuccessful()->run();

        $this->assertDatabaseCount('recycle_bin_items', 2);
        $this->assertSame(2, RecycleBinItem::whereNull('deleted_by')->whereNull('tenant_id')->count());
    }

    public function test_dry_run_with_scope_writes_nothing()
    {
        $this->discoverWorkbenchModels();

        $this->softDeleteWithoutTracking(PostFactory::new()->times(2)->create());

        $this->artisan('revive:discover-soft-deleted', ['--dry-run' => true, '--with-scope' => true])
            ->expectsOutputToContain('scoping information was analyzed')
            ->assertSuccessful()
            ->run();

        $this->assertDatabaseCount('recycle_bin_items', 0);
    }

    // --- Failures and exit code ---

    public function test_a_failing_model_does_not_stop_the_others_and_the_command_fails()
    {
        // Widget has no table, so querying it throws.
        $this->discoverWorkbenchModels(['Workbench\\App\\Domain\\Models\\', 'Workbench\\App\\Models\\']);

        $this->softDeleteWithoutTracking(PostFactory::new()->times(2)->create());

        $this->artisan('revive:discover-soft-deleted')
            ->expectsOutputToContain('Error processing Widget')
            ->assertFailed()
            ->run();

        $this->assertDatabaseCount('recycle_bin_items', 2);
        $this->assertDatabaseHas('recycle_bin_items', ['model_type' => Post::class]);
    }

    public function test_it_exits_successfully_when_no_model_fails()
    {
        $this->discoverWorkbenchModels();

        $this->softDeleteWithoutTracking(PostFactory::new()->times(2)->create());

        $this->artisan('revive:discover-soft-deleted')
            ->doesntExpectOutputToContain('Error processing')
            ->assertExitCode(0)
            ->run();
    }

    // --- Verbose breakdown ---

    public function test_verbose_breakdown_lists_counts_per_model_by_short_name()
    {
        $this->discoverWorkbenchModels();

        PostFactory::new()->create()->delete();
        $this->softDeleteWithoutTracking(PostFactory::new()->times(2)->create());

        $this->artisan('revive:discover-soft-deleted', ['-v' => true])
            ->expectsOutputToContain('Detailed breakdown')
            ->expectsOutputToContain('• Post: 2 discovered, 1 already tracked')
            ->doesntExpectOutputToContain('Workbench\\App\\Models\\Post:')
            ->assertSuccessful()
            ->run();
    }

    public function test_verbose_breakdown_lists_an_error_line_for_a_failed_model()
    {
        $this->discoverWorkbenchModels(['Workbench\\App\\Domain\\Models\\', 'Workbench\\App\\Models\\']);

        $this->artisan('revive:discover-soft-deleted', ['-v' => true])
            ->expectsOutputToContain('• Widget: Error - ')
            ->expectsOutputToContain('• Post: 0 discovered, 0 already tracked')
            ->assertFailed()
            ->run();
    }
}
