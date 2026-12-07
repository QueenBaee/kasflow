<?php

namespace App\Http\Controllers;

use App\Http\Requests\TestRadiusConnectionRequest;
use App\Http\Requests\UpdateRadiusSettingsRequest;
use App\Models\Setting;
use App\Services\RadiusSettingsService;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class RadiusSettingsController extends Controller
{
    use AuthorizesRequests;

    public function __construct(private readonly RadiusSettingsService $settingsService)
    {
    }

    public function edit(Request $request): Response
    {
        $this->authorize('viewAny', Setting::class);

        $user = $request->user();
        $stores = $user->stores;
        $storeId = $request->input('store_id');
        $currentStore = $storeId ? $stores->firstWhere('id', $storeId) : $stores->first();

        return Inertia::render('Owner/Settings/Radius', [
            'stores' => $stores,
            'currentStore' => $currentStore,
            'settings' => $this->settingsService->getForForm(),
        ]);
    }

    public function update(UpdateRadiusSettingsRequest $request): RedirectResponse
    {
        $this->authorize('update', Setting::class);

        $this->settingsService->save($request->validated(), $request->user());

        return redirect()->route('settings.radius.edit')
            ->with('success', 'Pengaturan FreeRADIUS berhasil disimpan.');
    }

    public function test(TestRadiusConnectionRequest $request): RedirectResponse|JsonResponse
    {
        $this->authorize('testConnection', Setting::class);

        $results = $this->settingsService->testConnection($request->validated());

        if ($request->wantsJson() && ! $request->header('X-Inertia')) {
            return response()->json($results);
        }

        return redirect()->route('settings.radius.edit')
            ->with('radiusTestResults', $results)
            ->with(
                $results['overall_ok'] ? 'success' : 'error',
                $results['overall_ok']
                    ? 'Test koneksi FreeRADIUS berhasil.'
                    : 'Sebagian pemeriksaan koneksi FreeRADIUS gagal.'
            );
    }
}
