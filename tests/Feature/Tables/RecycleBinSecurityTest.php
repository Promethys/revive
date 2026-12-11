<?php

namespace Promethys\Revive\Tests\Feature\Tables;

use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Promethys\Revive\RevivePlugin;
use Promethys\Revive\Tables\RecycleBin;
use Promethys\Revive\Tests\TestCase;
use Promethys\Revive\Tests\Traits\InteractsWithPanel;
use Workbench\App\Models\Post;
use Workbench\App\Models\Team;
use Workbench\App\Models\User;
use Workbench\Database\Factories\PostFactory;
use Workbench\Database\Factories\TeamFactory;
use Workbench\Database\Factories\UserFactory;

class RecycleBinSecurityTest extends TestCase
{
    use InteractsWithPanel;

    protected bool $authorized = true;

    // --- Locked properties ---

    public static function lockedPropertyProvider(): array
    {
        return [
            'user' => ['user', 999],
            'tenant' => ['tenant', 999],
            'models' => ['models', [Post::class]],
            'showAllRecords' => ['showAllRecords', true],
            'enableUserScoping' => ['enableUserScoping', false],
            'enableTenantScoping' => ['enableTenantScoping', false],
        ];
    }

    #[DataProvider('lockedPropertyProvider')]
    public function test_scoping_properties_cannot_be_updated_from_the_client(string $property, mixed $value)
    {
        $this->actingAs(UserFactory::new()->create());

        $component = Livewire::test(RecycleBin::class);

        $this->expectException(CannotUpdateLockedPropertyException::class);

        $component->set($property, $value);
    }

    public function test_a_user_cannot_see_or_force_delete_another_users_records_by_tampering_with_show_all_records()
    {
        $userA = UserFactory::new()->create();
        $userB = UserFactory::new()->create();

        $this->seedWithDeletedUserPosts($userB, 1);
        $postB = Post::withTrashed()->where('user_id', $userB->id)->first();
        $itemB = $postB->recycleBinItem;

        $this->actingAs($userA);

        $component = Livewire::test(RecycleBin::class)
            ->loadTable()
            ->assertCanNotSeeTableRecords([$itemB]);

        try {
            $component->set('showAllRecords', true);
            $this->fail('showAllRecords should be locked.');
        } catch (CannotUpdateLockedPropertyException) {
        }

        try {
            $component->callAction(TestAction::make('force_delete')->table($itemB));
        } catch (\Throwable) {
        }

        $this->assertNotNull(Post::withTrashed()->find($postB->id));
        $this->assertDatabaseHas('recycle_bin_items', ['id' => $itemB->id]);
    }

    // --- getQuery() fails closed ---

    public function test_no_records_are_listed_when_user_scoping_is_enabled_and_no_user_resolves()
    {
        $this->seedWithDeletedUserPosts(UserFactory::new()->create(), 3);

        Livewire::test(RecycleBin::class)
            ->loadTable()
            ->assertCountTableRecords(0);
    }

    public function test_no_records_are_listed_when_the_panel_has_tenancy_and_no_tenant_resolves()
    {
        $tenant = TeamFactory::new()->create();
        $user = UserFactory::new()->create(['team_id' => $tenant]);

        $this->registerPanelWithPlugin(options: ['tenant' => Team::class]);

        $this->actingAs($user);
        Filament::setTenant($tenant);
        $this->seedWithDeletedUserPosts($user, 2);
        Filament::setTenant(null);

        Livewire::test(RecycleBin::class)
            ->loadTable()
            ->assertCountTableRecords(0);
    }

    public function test_no_tenant_filter_is_applied_when_the_panel_has_no_tenancy()
    {
        $user = UserFactory::new()->create();

        $this->registerPanelWithPlugin();

        $this->actingAs($user);
        $this->seedWithDeletedUserPosts($user, 2);

        Livewire::test(RecycleBin::class)
            ->loadTable()
            ->assertCountTableRecords(2);
    }

    public function test_show_all_records_passed_to_mount_lists_every_record()
    {
        $this->seedWithDeletedUserPosts(UserFactory::new()->create(), 2);
        $this->seedWithDeletedUserPosts(UserFactory::new()->create(), 1);

        Livewire::test(RecycleBin::class, ['showAllRecords' => true])
            ->loadTable()
            ->assertCountTableRecords(3);
    }

    // --- Plugin authorization ---

    public function test_the_table_is_forbidden_when_the_plugin_denies_authorization()
    {
        $this->registerPanelWithPlugin(RevivePlugin::make()->authorize(false));

        $this->actingAs(UserFactory::new()->create());

        Livewire::test(RecycleBin::class)
            ->assertForbidden();
    }

    public function test_the_table_renders_when_the_plugin_grants_authorization()
    {
        $this->registerPanelWithPlugin(RevivePlugin::make()->authorize(true));

        $this->actingAs(UserFactory::new()->create());

        Livewire::test(RecycleBin::class)
            ->assertSuccessful();
    }

    public function test_actions_are_forbidden_when_authorization_is_revoked_after_mount()
    {
        $user = UserFactory::new()->create();

        $this->registerPanelWithPlugin(RevivePlugin::make()->authorize(fn () => $this->authorized));

        $this->actingAs($user);
        $this->seedWithDeletedUserPosts($user, 1);

        $post = Post::withTrashed()->where('user_id', $user->id)->first();
        $item = $post->recycleBinItem;

        $component = Livewire::test(RecycleBin::class)
            ->loadTable()
            ->assertCanSeeTableRecords([$item]);

        $this->authorized = false;

        $component->call('mountAction', 'restore', [], ['table' => true, 'recordKey' => $item->getKey()])
            ->assertForbidden();

        $this->assertTrue(Post::withTrashed()->find($post->id)->trashed());
        $this->assertDatabaseHas('recycle_bin_items', ['id' => $item->id]);
    }

    public function test_the_standalone_table_works_without_a_resolvable_plugin()
    {
        $user = UserFactory::new()->create();

        $this->actingAs($user);
        $this->seedWithDeletedUserPosts($user, 1);

        $this->assertNull(RevivePlugin::get());

        Livewire::test(RecycleBin::class)
            ->assertSuccessful()
            ->loadTable()
            ->assertCountTableRecords(1);
    }

    protected function seedWithDeletedUserPosts(User $user, int $count = 5): void
    {
        $posts = PostFactory::new()->times($count)->create(['user_id' => $user->id]);

        $posts->each(fn (Post $post) => $post->delete());
    }
}
