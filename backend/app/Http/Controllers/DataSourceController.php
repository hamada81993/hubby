<?php

namespace App\Http\Controllers;

use App\Models\Organization;
use App\Models\Store;
use App\Services\Catalogue\DataSource;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * "Where do your products, stock and prices come from?": an ERP, Hubby itself, or a main store.
 */
class DataSourceController extends Controller
{
    public function show(Request $request)
    {
        $org = Organization::findOrFail($request->header('X-Organization-Id'));
        $master = Store::where('organization_id', $org->id)->where('is_master', true)->first(['id', 'name', 'platform']);

        return response()->json([
            'data_source' => $org->data_source,
            'erp_linked_to_channels' => (bool) $org->erp_linked_to_channels,
            'master' => $master,
        ]);
    }

    public function update(Request $request, DataSource $dataSource)
    {
        $org = Organization::findOrFail($request->header('X-Organization-Id'));
        $role = $org->users()->where('users.id', $request->user()->id)->first()?->pivot->role;
        abort_unless(in_array($role, ['owner', 'admin'], true), 403);

        $data = $request->validate([
            'data_source' => ['required', Rule::in(DataSource::ALL)],
            'erp_linked_to_channels' => 'boolean',
        ]);
        $dataSource->choose($org, $data['data_source'], (bool) ($data['erp_linked_to_channels'] ?? false));

        return $this->show($request);
    }
}
