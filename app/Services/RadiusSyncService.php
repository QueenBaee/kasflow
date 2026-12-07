<?php

namespace App\Services;

use App\Enums\CustomerStatus;
use App\Enums\SyncStatus;
use App\Models\Customer;
use App\Models\InternetPackage;
use App\Models\RadiusCredential;
use App\Models\RadiusSyncLog;
use App\Models\RadiusSyncOutbox;
use App\Models\Store;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Single-entry-point service responsible for idempotent synchronization from Kasflow to FreeRADIUS tables.
 */
class RadiusSyncService
{
    public function __construct(private readonly ?RadiusSettingsService $settingsService = null)
    {
    }

    public function connection(): ConnectionInterface
    {
        return ($this->settingsService ?? app(RadiusSettingsService::class))->connection();
    }

    /**
     * Idempotently synchronize a customer's credentials, rejection/expiration state, group, and reply attributes.
     */
    public function syncCustomer(Customer $customer, ?RadiusSyncOutbox $outbox = null): array
    {
        $customer->loadMissing(['radiusCredential', 'activeSubscription.internetPackage']);

        $credential = $customer->radiusCredential;
        if (! $credential) {
            throw new RuntimeException("Customer {$customer->id} ({$customer->service_username}) has no RADIUS credential.");
        }

        $package = $customer->activeSubscription?->internetPackage;
        $username = $credential->username;
        $before = $this->snapshotCustomerState($username);

        $shouldReject = $this->shouldRejectCustomer($customer, $credential);
        $desiredGroup = $credential->active_group ?? $package?->radius_group_name;
        $authAttribute = config('radius.auth_attribute', 'Cleartext-Password');

        $this->connection()->transaction(function () use (
            $credential,
            $username,
            $shouldReject,
            $desiredGroup,
            $authAttribute
        ) {
            // 1. Credential password in radcheck (idempotent by username + attribute)
            $this->upsertUserAttribute(
                $this->table('radcheck'),
                $username,
                $authAttribute,
                ':=',
                $credential->getDecryptedPassword()
            );

            // 2. Rejection status (Auth-Type := Reject)
            if ($shouldReject) {
                $this->upsertUserAttribute($this->table('radcheck'), $username, 'Auth-Type', ':=', 'Reject');
            } else {
                $this->deleteUserAttribute($this->table('radcheck'), $username, 'Auth-Type');
            }

            // 3. Expiration attribute
            if (! $shouldReject && $credential->expiration_at !== null) {
                $this->upsertUserAttribute(
                    $this->table('radcheck'),
                    $username,
                    'Expiration',
                    ':=',
                    $credential->expiration_at->format('d M Y H:i:s')
                );
            } else {
                $this->deleteUserAttribute($this->table('radcheck'), $username, 'Expiration');
            }

            // 4. Group membership in radusergroup
            $this->syncUserGroup($username, $desiredGroup);

            // 5. Per-customer reply attributes in radreply
            $this->syncUserReplyAttributes($username, $credential->reply_attributes ?? []);
        });

        if ($package) {
            $this->syncPackage($package, $outbox);
        }

        $after = $this->snapshotCustomerState($username);

        $customer->forceFill([
            'sync_status' => SyncStatus::Synced,
            'sync_error' => null,
            'last_synced_at' => now(),
        ])->save();

        $this->recordLog(
            storeId: $customer->store_id,
            customerId: $customer->id,
            outboxId: $outbox?->id,
            username: $username,
            operation: 'sync_customer',
            before: $before,
            after: $after,
            status: 'success'
        );

        return ['before' => $before, 'after' => $after];
    }

    /**
     * Idempotently synchronize an InternetPackage into FreeRADIUS radgroupreply.
     */
    public function syncPackage(InternetPackage $package, ?RadiusSyncOutbox $outbox = null): array
    {
        $groupName = $package->radius_group_name;
        $before = $this->snapshotGroupState($groupName);
        $desiredAttributes = $package->toRadiusGroupReplyAttributes();
        $desiredKeys = array_column($desiredAttributes, 'attribute');

        $this->connection()->transaction(function () use ($groupName, $desiredAttributes, $desiredKeys) {
            $table = $this->table('radgroupreply');

            $this->connection()->table($table)
                ->where('groupname', $groupName)
                ->whereNotIn('attribute', $desiredKeys)
                ->delete();

            foreach ($desiredAttributes as $attr) {
                $this->upsertGroupAttribute($table, $groupName, $attr['attribute'], $attr['op'], $attr['value']);
            }
        });

        $after = $this->snapshotGroupState($groupName);

        $this->recordLog(
            storeId: $package->store_id,
            customerId: null,
            outboxId: $outbox?->id,
            username: $groupName,
            operation: 'sync_package',
            before: $before,
            after: $after,
            status: 'success'
        );

        return ['before' => $before, 'after' => $after];
    }

    /**
     * Remove a closed/soft-deleted customer's rows from FreeRADIUS tables (after retention period).
     */
    public function purgeCustomer(Customer $customer, ?RadiusSyncOutbox $outbox = null): array
    {
        $username = $customer->service_username;
        $before = $this->snapshotCustomerState($username);

        $this->connection()->transaction(function () use ($username) {
            $this->connection()->table($this->table('radcheck'))->where('username', $username)->delete();
            $this->connection()->table($this->table('radreply'))->where('username', $username)->delete();
            $this->connection()->table($this->table('radusergroup'))->where('username', $username)->delete();
        });

        $after = $this->snapshotCustomerState($username);

        $this->recordLog(
            storeId: $customer->store_id,
            customerId: $customer->id,
            outboxId: $outbox?->id,
            username: $username,
            operation: 'purge_customer',
            before: $before,
            after: $after,
            status: 'success'
        );

        return ['before' => $before, 'after' => $after];
    }

    /**
     * Compare Kasflow state against FreeRADIUS tables for a store and optionally repair mismatches.
     *
     * @return array{checked_customers: int, checked_packages: int, discrepancies: array<int, array<string, mixed>>, repaired: int}
     */
    public function reconcileStore(Store $store, bool $repair = false): array
    {
        $discrepancies = [];
        $repaired = 0;

        $packages = InternetPackage::where('store_id', $store->id)->get();
        foreach ($packages as $package) {
            $expected = $package->toRadiusGroupReplyAttributes();
            $actual = $this->connection()->table($this->table('radgroupreply'))
                ->where('groupname', $package->radius_group_name)
                ->get(['attribute', 'op', 'value'])
                ->map(fn ($row) => ['attribute' => $row->attribute, 'op' => $row->op, 'value' => $row->value])
                ->values()
                ->all();

            if ($this->normalizeAttributes($expected) !== $this->normalizeAttributes($actual)) {
                $discrepancies[] = [
                    'type' => 'package_mismatch',
                    'package_id' => $package->id,
                    'groupname' => $package->radius_group_name,
                ];

                if ($repair) {
                    $this->syncPackage($package);
                    $repaired++;
                }
            }
        }

        $customers = Customer::withTrashed()
            ->where('store_id', $store->id)
            ->with(['radiusCredential', 'activeSubscription.internetPackage'])
            ->get();

        foreach ($customers as $customer) {
            if (! $customer->radiusCredential) {
                continue;
            }

            if ($this->hasCustomerDiscrepancy($customer)) {
                $discrepancies[] = [
                    'type' => 'customer_mismatch',
                    'customer_id' => $customer->id,
                    'username' => $customer->service_username,
                ];

                if ($repair) {
                    $this->syncCustomer($customer);
                    $repaired++;
                }
            }
        }

        return [
            'checked_customers' => $customers->count(),
            'checked_packages' => $packages->count(),
            'discrepancies' => $discrepancies,
            'repaired' => $repaired,
        ];
    }

    /**
     * Detect orphan RADIUS usernames not present in Kasflow customers table (including trashed).
     *
     * @return array<int, string>
     */
    public function findOrphanUsernames(bool $repair = false): array
    {
        $radiusUsernames = $this->connection()->table($this->table('radcheck'))
            ->distinct()
            ->pluck('username')
            ->merge(
                $this->connection()->table($this->table('radusergroup'))
                    ->distinct()
                    ->pluck('username')
            )
            ->unique()
            ->values();

        $knownUsernames = Customer::withTrashed()->pluck('service_username')->flip();

        $orphans = $radiusUsernames
            ->reject(fn (string $username) => $knownUsernames->has($username))
            ->values()
            ->all();

        if ($repair && count($orphans) > 0) {
            $this->connection()->transaction(function () use ($orphans) {
                $this->connection()->table($this->table('radcheck'))->whereIn('username', $orphans)->delete();
                $this->connection()->table($this->table('radreply'))->whereIn('username', $orphans)->delete();
                $this->connection()->table($this->table('radusergroup'))->whereIn('username', $orphans)->delete();
            });
        }

        return $orphans;
    }

    /**
     * Record a failed sync attempt in radius_sync_logs and flag the customer.
     */
    public function recordFailure(
        int $storeId,
        ?Customer $customer,
        ?RadiusSyncOutbox $outbox,
        string $operation,
        string $errorMessage
    ): void {
        if ($customer) {
            $customer->forceFill([
                'sync_status' => SyncStatus::Failed,
                'sync_error' => $errorMessage,
            ])->save();
        }

        $this->recordLog(
            storeId: $storeId,
            customerId: $customer?->id,
            outboxId: $outbox?->id,
            username: $customer?->service_username,
            operation: $operation,
            before: null,
            after: null,
            status: 'failed',
            errorMessage: $errorMessage
        );
    }

    private function shouldRejectCustomer(Customer $customer, RadiusCredential $credential): bool
    {
        if ($customer->trashed() || $credential->is_rejected) {
            return true;
        }

        return $customer->status !== CustomerStatus::Active;
    }

    private function hasCustomerDiscrepancy(Customer $customer): bool
    {
        $credential = $customer->radiusCredential;
        $username = $credential->username;
        $shouldReject = $this->shouldRejectCustomer($customer, $credential);
        $authAttr = config('radius.auth_attribute', 'Cleartext-Password');

        $radcheck = $this->connection()->table($this->table('radcheck'))
            ->where('username', $username)
            ->get(['attribute', 'value'])
            ->keyBy('attribute');

        $passwordRow = $radcheck->get($authAttr);
        if (! $passwordRow || $passwordRow->value !== $credential->getDecryptedPassword()) {
            return true;
        }

        $hasRejectRow = $radcheck->has('Auth-Type') && $radcheck->get('Auth-Type')->value === 'Reject';
        if ($shouldReject !== $hasRejectRow) {
            return true;
        }

        $expectedGroup = $credential->active_group ?? $customer->activeSubscription?->internetPackage?->radius_group_name;
        $actualGroup = $this->connection()->table($this->table('radusergroup'))
            ->where('username', $username)
            ->value('groupname');

        if ($expectedGroup !== $actualGroup) {
            return true;
        }

        return false;
    }

    private function upsertUserAttribute(string $table, string $username, string $attribute, string $op, string $value): void
    {
        $this->upsertEntityAttribute($table, 'username', $username, $attribute, $op, $value);
    }

    private function upsertGroupAttribute(string $table, string $groupName, string $attribute, string $op, string $value): void
    {
        $this->upsertEntityAttribute($table, 'groupname', $groupName, $attribute, $op, $value);
    }

    private function upsertEntityAttribute(
        string $table,
        string $entityColumn,
        string $entityValue,
        string $attribute,
        string $op,
        string $value
    ): void {
        $existingIds = $this->connection()->table($table)
            ->where($entityColumn, $entityValue)
            ->where('attribute', $attribute)
            ->orderBy('id')
            ->pluck('id');

        if ($existingIds->isEmpty()) {
            $this->connection()->table($table)->insert([
                $entityColumn => $entityValue,
                'attribute' => $attribute,
                'op' => $op,
                'value' => $value,
            ]);

            return;
        }

        $keepId = $existingIds->first();
        if ($existingIds->count() > 1) {
            $this->connection()->table($table)
                ->whereIn('id', $existingIds->slice(1)->all())
                ->delete();
        }

        $this->connection()->table($table)
            ->where('id', $keepId)
            ->update(['op' => $op, 'value' => $value]);
    }

    private function deleteUserAttribute(string $table, string $username, string $attribute): void
    {
        $this->connection()->table($table)
            ->where('username', $username)
            ->where('attribute', $attribute)
            ->delete();
    }

    private function syncUserGroup(string $username, ?string $groupName): void
    {
        $table = $this->table('radusergroup');

        if (! $groupName) {
            $this->connection()->table($table)->where('username', $username)->delete();

            return;
        }

        $existing = $this->connection()->table($table)
            ->where('username', $username)
            ->get();

        if ($existing->count() === 1 && $existing->first()->groupname === $groupName) {
            return;
        }

        $this->connection()->table($table)->where('username', $username)->delete();
        $this->connection()->table($table)->insert([
            'username' => $username,
            'groupname' => $groupName,
            'priority' => 1,
        ]);
    }

    private function syncUserReplyAttributes(string $username, array $replyAttributes): void
    {
        $table = $this->table('radreply');

        if (empty($replyAttributes)) {
            $this->connection()->table($table)->where('username', $username)->delete();

            return;
        }

        $desiredKeys = array_column($replyAttributes, 'attribute');
        $this->connection()->table($table)
            ->where('username', $username)
            ->whereNotIn('attribute', $desiredKeys)
            ->delete();

        foreach ($replyAttributes as $attr) {
            $this->upsertUserAttribute(
                $table,
                $username,
                $attr['attribute'],
                $attr['op'] ?? ':=',
                (string) $attr['value']
            );
        }
    }

    private function snapshotCustomerState(string $username): array
    {
        $secretAttributes = ['Cleartext-Password', 'NT-Password', 'User-Password'];

        $radcheck = $this->connection()->table($this->table('radcheck'))
            ->where('username', $username)
            ->get(['attribute', 'op', 'value'])
            ->map(fn ($row) => [
                'attribute' => $row->attribute,
                'op' => $row->op,
                'value' => in_array($row->attribute, $secretAttributes, true) ? '***' : $row->value,
            ])
            ->values()
            ->all();

        $radreply = $this->connection()->table($this->table('radreply'))
            ->where('username', $username)
            ->get(['attribute', 'op', 'value'])
            ->map(fn ($row) => ['attribute' => $row->attribute, 'op' => $row->op, 'value' => $row->value])
            ->values()
            ->all();

        $radusergroup = $this->connection()->table($this->table('radusergroup'))
            ->where('username', $username)
            ->get(['groupname', 'priority'])
            ->map(fn ($row) => ['groupname' => $row->groupname, 'priority' => $row->priority])
            ->values()
            ->all();

        return [
            'radcheck' => $radcheck,
            'radreply' => $radreply,
            'radusergroup' => $radusergroup,
        ];
    }

    private function snapshotGroupState(string $groupName): array
    {
        return $this->connection()->table($this->table('radgroupreply'))
            ->where('groupname', $groupName)
            ->get(['attribute', 'op', 'value'])
            ->map(fn ($row) => ['attribute' => $row->attribute, 'op' => $row->op, 'value' => $row->value])
            ->values()
            ->all();
    }

    private function normalizeAttributes(array $attributes): array
    {
        usort($attributes, fn ($a, $b) => strcmp($a['attribute'], $b['attribute']));

        return $attributes;
    }

    private function recordLog(
        int $storeId,
        ?int $customerId,
        ?int $outboxId,
        ?string $username,
        string $operation,
        ?array $before,
        ?array $after,
        string $status,
        ?string $errorMessage = null
    ): void {
        RadiusSyncLog::create([
            'store_id' => $storeId,
            'customer_id' => $customerId,
            'outbox_id' => $outboxId,
            'username' => $username,
            'operation' => $operation,
            'before_state' => $before,
            'after_state' => $after,
            'status' => $status,
            'error_message' => $errorMessage,
            'executed_at' => now(),
        ]);
    }

    private function table(string $key): string
    {
        return config("radius.tables.{$key}", $key);
    }
}
