<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Store;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Read-only reporting service reading MikroTik accounting records from FreeRADIUS radacct.
 *
 * Note on RADIUS octet direction from the NAS perspective:
 * - acctinputoctets  = bytes uploaded by the subscriber (input to NAS)
 * - acctoutputoctets = bytes downloaded by the subscriber (output from NAS)
 */
class RadiusUsageReportService
{
    public function __construct(private readonly ?RadiusSettingsService $settingsService = null)
    {
    }

    public function connection(): ConnectionInterface
    {
        return ($this->settingsService ?? app(RadiusSettingsService::class))->connection();
    }

    /**
     * Summarize online duration, upload/download volume, and session counts for one customer.
     *
     * @return array{
     *     customer_id: int,
     *     username: string,
     *     total_sessions: int,
     *     active_sessions: int,
     *     total_duration_seconds: int,
     *     upload_bytes: int,
     *     download_bytes: int,
     *     total_bytes: int,
     *     last_session_start: ?string,
     *     last_session_stop: ?string,
     *     last_framed_ip: ?string
     * }
     */
    public function customerUsageSummary(
        Customer $customer,
        ?Carbon $startDate = null,
        ?Carbon $endDate = null
    ): array {
        $baseQuery = $this->baseRadacctQuery([$customer->service_username], $startDate, $endDate);

        $aggregate = (clone $baseQuery)
            ->selectRaw('COUNT(*) as total_sessions')
            ->selectRaw('SUM(CASE WHEN acctstoptime IS NULL THEN 1 ELSE 0 END) as active_sessions')
            ->selectRaw('COALESCE(SUM(acctsessiontime), 0) as total_duration_seconds')
            ->selectRaw('COALESCE(SUM(acctinputoctets), 0) as upload_bytes')
            ->selectRaw('COALESCE(SUM(acctoutputoctets), 0) as download_bytes')
            ->first();

        $latest = (clone $baseQuery)
            ->orderByDesc('acctstarttime')
            ->orderByDesc('radacctid')
            ->first(['acctstarttime', 'acctstoptime', 'framedipaddress']);

        $upload = (int) ($aggregate->upload_bytes ?? 0);
        $download = (int) ($aggregate->download_bytes ?? 0);

        return [
            'customer_id' => $customer->id,
            'username' => $customer->service_username,
            'total_sessions' => (int) ($aggregate->total_sessions ?? 0),
            'active_sessions' => (int) ($aggregate->active_sessions ?? 0),
            'total_duration_seconds' => (int) ($aggregate->total_duration_seconds ?? 0),
            'upload_bytes' => $upload,
            'download_bytes' => $download,
            'total_bytes' => $upload + $download,
            'last_session_start' => $latest?->acctstarttime,
            'last_session_stop' => $latest?->acctstoptime,
            'last_framed_ip' => $latest?->framedipaddress,
        ];
    }

    /**
     * Paginated session history for a single customer.
     */
    public function customerSessions(
        Customer $customer,
        ?Carbon $startDate = null,
        ?Carbon $endDate = null,
        int $perPage = 25
    ): LengthAwarePaginator {
        return $this->baseRadacctQuery([$customer->service_username], $startDate, $endDate)
            ->select([
                'radacctid',
                'acctsessionid',
                'acctuniqueid',
                'username',
                'nasipaddress',
                'acctstarttime',
                'acctupdatetime',
                'acctstoptime',
                'acctsessiontime',
                'acctinputoctets',
                'acctoutputoctets',
                'framedipaddress',
                'acctterminatecause',
            ])
            ->orderByDesc('acctstarttime')
            ->orderByDesc('radacctid')
            ->paginate($perPage);
    }

    /**
     * List currently active sessions (acctstoptime IS NULL) scoped to a store's customers.
     */
    public function storeActiveSessions(Store $store): Collection
    {
        $usernames = $this->storeUsernames($store);
        if (empty($usernames)) {
            return collect();
        }

        return $this->baseRadacctQuery($usernames)
            ->whereNull('acctstoptime')
            ->select([
                'radacctid',
                'acctsessionid',
                'username',
                'nasipaddress',
                'acctstarttime',
                'acctupdatetime',
                'acctsessiontime',
                'acctinputoctets',
                'acctoutputoctets',
                'framedipaddress',
            ])
            ->orderByDesc('acctstarttime')
            ->get();
    }

    /**
     * Store-wide usage summary scoped strictly to customers belonging to the given store.
     *
     * @return array{
     *     store_id: int,
     *     total_sessions: int,
     *     active_sessions: int,
     *     total_duration_seconds: int,
     *     upload_bytes: int,
     *     download_bytes: int,
     *     total_bytes: int
     * }
     */
    public function storeUsageSummary(
        Store $store,
        ?Carbon $startDate = null,
        ?Carbon $endDate = null
    ): array {
        $usernames = $this->storeUsernames($store);
        if (empty($usernames)) {
            return [
                'store_id' => $store->id,
                'total_sessions' => 0,
                'active_sessions' => 0,
                'total_duration_seconds' => 0,
                'upload_bytes' => 0,
                'download_bytes' => 0,
                'total_bytes' => 0,
            ];
        }

        $aggregate = $this->baseRadacctQuery($usernames, $startDate, $endDate)
            ->selectRaw('COUNT(*) as total_sessions')
            ->selectRaw('SUM(CASE WHEN acctstoptime IS NULL THEN 1 ELSE 0 END) as active_sessions')
            ->selectRaw('COALESCE(SUM(acctsessiontime), 0) as total_duration_seconds')
            ->selectRaw('COALESCE(SUM(acctinputoctets), 0) as upload_bytes')
            ->selectRaw('COALESCE(SUM(acctoutputoctets), 0) as download_bytes')
            ->first();

        $upload = (int) ($aggregate->upload_bytes ?? 0);
        $download = (int) ($aggregate->download_bytes ?? 0);

        return [
            'store_id' => $store->id,
            'total_sessions' => (int) ($aggregate->total_sessions ?? 0),
            'active_sessions' => (int) ($aggregate->active_sessions ?? 0),
            'total_duration_seconds' => (int) ($aggregate->total_duration_seconds ?? 0),
            'upload_bytes' => $upload,
            'download_bytes' => $download,
            'total_bytes' => $upload + $download,
        ];
    }

    /**
     * @param  array<int, string>  $usernames
     */
    private function baseRadacctQuery(
        array $usernames,
        ?Carbon $startDate = null,
        ?Carbon $endDate = null
    ): Builder {
        $query = $this->connection()
            ->table(config('radius.tables.radacct', 'radacct'))
            ->whereIn('username', $usernames);

        if ($startDate) {
            $query->where('acctstarttime', '>=', $startDate->copy()->startOfDay()->toDateTimeString());
        }

        if ($endDate) {
            $query->where('acctstarttime', '<=', $endDate->copy()->endOfDay()->toDateTimeString());
        }

        return $query;
    }

    /**
     * @return array<int, string>
     */
    private function storeUsernames(Store $store): array
    {
        return Customer::withTrashed()
            ->where('store_id', $store->id)
            ->pluck('service_username')
            ->all();
    }
}
