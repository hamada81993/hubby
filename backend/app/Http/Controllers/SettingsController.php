<?php

namespace App\Http\Controllers;

use App\Models\Organization;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SettingsController extends Controller
{
    /**
     * Update the authenticated user's profile.
     */
    public function updateProfile(Request $request)
    {
        $user = $request->user();

        $data = $request->validate([
            'name' => 'required|string|max:255',
            'email' => ['required', 'email', Rule::unique('users', 'email')->ignore($user->id)],
        ]);

        $user->update($data);

        return response()->json($user->fresh()->load('organizations'));
    }

    /**
     * Change the authenticated user's password.
     */
    public function changePassword(Request $request)
    {
        $user = $request->user();

        $request->validate([
            'current_password' => 'required|string',
            'password' => 'required|string|min:8|confirmed',
        ]);

        if (!Hash::check($request->current_password, $user->password)) {
            throw ValidationException::withMessages([
                'current_password' => ['The current password is incorrect.'],
            ]);
        }

        $user->update(['password' => Hash::make($request->password)]);

        return response()->json(['message' => 'Password updated successfully']);
    }

    /**
     * Delete the signed-in person's account, after they type their password.
     *
     * An organisation they are the only member of goes with them, with everything in it
     * (stores, orders, products). An organisation other people also use stays: they leave it,
     * and if they were its owner another owner, or else the longest-standing member, takes over.
     */
    public function deleteAccount(Request $request)
    {
        $user = $request->user();
        $request->validate(['password' => 'required|string']);

        if (! Hash::check($request->password, $user->password)) {
            throw ValidationException::withMessages(['password' => ['The password is incorrect.']]);
        }

        DB::transaction(function () use ($user) {
            foreach ($user->organizations()->get() as $organization) {
                $others = $organization->users()->where('users.id', '!=', $user->id)->orderBy('organization_user.id')->get();
                if ($others->isEmpty()) {
                    $organization->delete();

                    continue;
                }
                $organization->users()->detach($user->id);
                $heir = $others->first(fn ($member) => $member->pivot->role === 'owner') ?? $others->first();
                $organization->users()->updateExistingPivot($heir->id, ['role' => 'owner']);
                // The organisation row is deleted with its owner, so it is handed over first.
                if ((int) $organization->owner_id === (int) $user->id) {
                    $organization->forceFill(['owner_id' => $heir->id])->save();
                }
            }
            $user->tokens()->delete();
            // Deleted by query: the model's role trait cleans tables this app never created.
            $user->newQuery()->whereKey($user->id)->delete();
        });

        return response()->json(['message' => 'Your account has been deleted.']);
    }

    /** The notification toggles we support, with their defaults. */
    private const NOTIFICATION_DEFAULTS = [
        'new_orders' => true,
        'inventory_alerts' => true,
        'security_updates' => true,
        'marketing' => false,
    ];

    /**
     * Get the authenticated user's notification preferences (merged with defaults).
     */
    public function getNotificationPreferences(Request $request)
    {
        $prefs = $request->user()->notification_preferences ?? [];

        return response()->json(array_merge(self::NOTIFICATION_DEFAULTS, $prefs));
    }

    /**
     * Update the authenticated user's notification preferences.
     */
    public function updateNotificationPreferences(Request $request)
    {
        $user = $request->user();

        $data = $request->validate([
            'new_orders' => 'boolean',
            'inventory_alerts' => 'boolean',
            'security_updates' => 'boolean',
            'marketing' => 'boolean',
        ]);

        $merged = array_merge(self::NOTIFICATION_DEFAULTS, $user->notification_preferences ?? [], $data);
        $user->update(['notification_preferences' => $merged]);

        return response()->json($merged);
    }

    /**
     * Update the active organization's name.
     */
    /** Where this organisation issues its tax invoices: `hubby` or `accounting`. */
    public function invoiceSource(Request $request)
    {
        $organization = Organization::findOrFail($request->header('X-Organization-Id'));

        return response()->json(['invoice_source' => $organization->invoice_source ?? 'hubby']);
    }

    public function updateInvoiceSource(Request $request)
    {
        $organization = Organization::findOrFail($request->header('X-Organization-Id'));
        $role = $organization->users()->where('users.id', $request->user()->id)->first()?->pivot->role;
        abort_unless(in_array($role, ['owner', 'admin'], true), 403);

        $data = $request->validate(['invoice_source' => ['required', Rule::in(['hubby', 'accounting'])]]);
        $organization->update($data);

        return response()->json(['invoice_source' => $organization->invoice_source]);
    }

    public function updateOrganization(Request $request)
    {
        $organizationId = $request->header('X-Organization-Id');
        $organization = Organization::findOrFail($organizationId);

        $data = $request->validate([
            'name' => 'required|string|max:255',
        ]);

        $organization->update(['name' => $data['name']]);

        return response()->json($organization->fresh());
    }
}
