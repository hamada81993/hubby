<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A person can delete their own account from inside the app (required by both app stores). */
class AccountDeletionTest extends TestCase
{
    use RefreshDatabase;

    private function signedIn(User $user): array
    {
        return ['Authorization' => 'Bearer '.$user->createToken('test')->plainTextToken];
    }

    public function test_the_password_is_needed(): void
    {
        $user = User::factory()->create(['password' => bcrypt('right-password')]);

        $this->withHeaders($this->signedIn($user))->deleteJson('/api/account', ['password' => 'wrong'])->assertStatus(422);

        $this->assertNotNull($user->fresh());
    }

    public function test_an_organisation_only_they_use_is_deleted_with_them(): void
    {
        $user = User::factory()->create(['password' => bcrypt('right-password')]);
        $org = $this->makeOrganization($user);
        $user->organizations()->syncWithoutDetaching([$org->id => ['role' => 'owner']]);
        Store::create(['organization_id' => $org->id, 'name' => 'Shop', 'platform' => 'salla', 'status' => 'connected']);

        $this->withHeaders($this->signedIn($user))->deleteJson('/api/account', ['password' => 'right-password'])->assertOk();

        $this->assertNull(User::find($user->id));
        $this->assertNull(Organization::find($org->id));
        $this->assertSame(0, Store::count());
        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_a_shared_organisation_stays_and_gets_a_new_owner(): void
    {
        $owner = User::factory()->create(['password' => bcrypt('right-password')]);
        $colleague = User::factory()->create();
        $org = $this->makeOrganization($owner);
        $owner->organizations()->syncWithoutDetaching([$org->id => ['role' => 'owner']]);
        $colleague->organizations()->attach($org->id, ['role' => 'member']);

        $this->withHeaders($this->signedIn($owner))->deleteJson('/api/account', ['password' => 'right-password'])->assertOk();

        $this->assertNull(User::find($owner->id));
        $this->assertNotNull(Organization::find($org->id));
        $this->assertSame('owner', $org->users()->where('users.id', $colleague->id)->first()->pivot->role);
    }
}
