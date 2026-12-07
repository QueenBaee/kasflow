<template>
    <OwnerLayout :stores="stores" :current-store="currentStore">
        <div class="max-w-3xl space-y-6">
            <div>
                <h1 class="text-3xl font-bold text-gray-900">Pengaturan FreeRADIUS</h1>
                <p class="mt-1 text-sm text-gray-600">
                    Konfigurasi global untuk semua store. Nilai tersimpan di database dan menimpa konfigurasi .env sebagai fallback.
                </p>
            </div>

            <form
                @submit.prevent="handleSubmit"
                aria-labelledby="radius-settings-heading"
                class="bg-white rounded-lg shadow p-6 space-y-8"
            >
                <h2 id="radius-settings-heading" class="sr-only">Formulir Pengaturan FreeRADIUS</h2>

                <!-- 1. Database RADIUS -->
                <fieldset class="space-y-4">
                    <legend class="text-lg font-semibold text-gray-900 border-b border-gray-200 pb-2 w-full">
                        Koneksi Database FreeRADIUS
                    </legend>

                    <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                        <div class="md:col-span-2">
                            <label for="db_host" class="block text-sm font-medium text-gray-700 mb-1">
                                Host DB RADIUS <span aria-hidden="true" class="text-red-600">*</span>
                            </label>
                            <input
                                id="db_host"
                                name="db_host"
                                v-model="form.db_host"
                                type="text"
                                required
                                autocorrect="off"
                                autocapitalize="none"
                                spellcheck="false"
                                :aria-invalid="form.errors.db_host ? 'true' : 'false'"
                                :aria-describedby="form.errors.db_host ? 'db_host-error' : undefined"
                                class="w-full px-4 py-2.5 border border-gray-400 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500"
                                :class="{ 'border-red-600': form.errors.db_host }"
                                placeholder="127.0.0.1"
                            />
                            <p v-if="form.errors.db_host" id="db_host-error" class="mt-1 text-sm text-red-600">
                                {{ form.errors.db_host }}
                            </p>
                        </div>

                        <div>
                            <label for="db_port" class="block text-sm font-medium text-gray-700 mb-1">
                                Port DB <span aria-hidden="true" class="text-red-600">*</span>
                            </label>
                            <input
                                id="db_port"
                                name="db_port"
                                v-model="form.db_port"
                                type="text"
                                inputmode="numeric"
                                pattern="\d+"
                                required
                                :aria-invalid="form.errors.db_port ? 'true' : 'false'"
                                :aria-describedby="form.errors.db_port ? 'db_port-error' : undefined"
                                class="w-full px-4 py-2.5 border border-gray-400 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500"
                                :class="{ 'border-red-600': form.errors.db_port }"
                                placeholder="3306"
                            />
                            <p v-if="form.errors.db_port" id="db_port-error" class="mt-1 text-sm text-red-600">
                                {{ form.errors.db_port }}
                            </p>
                        </div>
                    </div>

                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                        <div>
                            <label for="db_database" class="block text-sm font-medium text-gray-700 mb-1">
                                Nama Database <span aria-hidden="true" class="text-red-600">*</span>
                            </label>
                            <input
                                id="db_database"
                                name="db_database"
                                v-model="form.db_database"
                                type="text"
                                required
                                autocorrect="off"
                                autocapitalize="none"
                                spellcheck="false"
                                :aria-invalid="form.errors.db_database ? 'true' : 'false'"
                                :aria-describedby="form.errors.db_database ? 'db_database-error' : undefined"
                                class="w-full px-4 py-2.5 border border-gray-400 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500"
                                :class="{ 'border-red-600': form.errors.db_database }"
                                placeholder="radius"
                            />
                            <p v-if="form.errors.db_database" id="db_database-error" class="mt-1 text-sm text-red-600">
                                {{ form.errors.db_database }}
                            </p>
                        </div>

                        <div>
                            <label for="db_username" class="block text-sm font-medium text-gray-700 mb-1">
                                Username DB <span aria-hidden="true" class="text-red-600">*</span>
                            </label>
                            <input
                                id="db_username"
                                name="db_username"
                                v-model="form.db_username"
                                type="text"
                                required
                                autocorrect="off"
                                autocapitalize="none"
                                spellcheck="false"
                                :aria-invalid="form.errors.db_username ? 'true' : 'false'"
                                :aria-describedby="form.errors.db_username ? 'db_username-error' : undefined"
                                class="w-full px-4 py-2.5 border border-gray-400 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500"
                                :class="{ 'border-red-600': form.errors.db_username }"
                                placeholder="radius"
                            />
                            <p v-if="form.errors.db_username" id="db_username-error" class="mt-1 text-sm text-red-600">
                                {{ form.errors.db_username }}
                            </p>
                        </div>
                    </div>

                    <div>
                        <label for="db_password" class="block text-sm font-medium text-gray-700 mb-1">
                            Password DB
                        </label>
                        <div class="flex gap-2">
                            <input
                                id="db_password"
                                name="db_password"
                                v-model="form.db_password"
                                :type="showDbPassword ? 'text' : 'password'"
                                autocomplete="new-password"
                                :aria-invalid="form.errors.db_password ? 'true' : 'false'"
                                :aria-describedby="dbPasswordDescribedBy"
                                class="flex-1 px-4 py-2.5 border border-gray-400 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500"
                                :class="{ 'border-red-600': form.errors.db_password }"
                                :placeholder="settings.has_db_password ? 'Tersimpan terenkripsi (kosongkan jika tetap)' : 'Masukkan password DB'"
                            />
                            <button
                                type="button"
                                @click="showDbPassword = !showDbPassword"
                                :aria-pressed="showDbPassword ? 'true' : 'false'"
                                class="px-3 py-2 text-sm font-medium text-gray-700 bg-gray-100 hover:bg-gray-200 border border-gray-300 rounded-lg focus-visible:outline-2 focus-visible:outline-blue-600"
                            >
                                {{ showDbPassword ? 'Sembunyikan' : 'Tampilkan' }}
                            </button>
                        </div>
                        <p id="db_password-help" class="mt-1 text-xs text-gray-500">
                            {{ settings.has_db_password ? 'Password saat ini sudah tersimpan terenkripsi. Kosongkan jika tidak ingin mengubah.' : 'Password akan disimpan terenkripsi.' }}
                        </p>
                        <p v-if="form.errors.db_password" id="db_password-error" class="mt-1 text-sm text-red-600">
                            {{ form.errors.db_password }}
                        </p>
                    </div>
                </fieldset>

                <!-- 2. MikroTik CoA -->
                <fieldset class="space-y-4">
                    <legend class="text-lg font-semibold text-gray-900 border-b border-gray-200 pb-2 w-full">
                        MikroTik CoA (Change of Authorization)
                    </legend>

                    <div class="flex items-center justify-between py-1">
                        <div>
                            <label for="coa_enabled" class="text-sm font-medium text-gray-900 cursor-pointer">
                                Aktifkan CoA Disconnect-Request
                            </label>
                            <p class="text-xs text-gray-500">
                                Memutus sesi PPPoE aktif secara langsung saat suspend atau ganti paket.
                            </p>
                        </div>
                        <input
                            id="coa_enabled"
                            name="coa_enabled"
                            v-model="form.coa_enabled"
                            type="checkbox"
                            role="switch"
                            :aria-checked="form.coa_enabled ? 'true' : 'false'"
                            class="h-5 w-5 rounded border-gray-400 text-blue-600 focus:ring-2 focus:ring-blue-500 cursor-pointer"
                        />
                    </div>

                    <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                        <div class="md:col-span-2">
                            <label for="coa_host" class="block text-sm font-medium text-gray-700 mb-1">
                                Host / IP MikroTik <span aria-hidden="true" class="text-red-600">*</span>
                            </label>
                            <input
                                id="coa_host"
                                name="coa_host"
                                v-model="form.coa_host"
                                type="text"
                                required
                                autocorrect="off"
                                autocapitalize="none"
                                spellcheck="false"
                                :aria-invalid="form.errors.coa_host ? 'true' : 'false'"
                                :aria-describedby="form.errors.coa_host ? 'coa_host-error' : undefined"
                                class="w-full px-4 py-2.5 border border-gray-400 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500"
                                :class="{ 'border-red-600': form.errors.coa_host }"
                                placeholder="192.168.88.1"
                            />
                            <p v-if="form.errors.coa_host" id="coa_host-error" class="mt-1 text-sm text-red-600">
                                {{ form.errors.coa_host }}
                            </p>
                        </div>

                        <div>
                            <label for="coa_port" class="block text-sm font-medium text-gray-700 mb-1">
                                Port UDP CoA <span aria-hidden="true" class="text-red-600">*</span>
                            </label>
                            <input
                                id="coa_port"
                                name="coa_port"
                                v-model="form.coa_port"
                                type="text"
                                inputmode="numeric"
                                pattern="\d+"
                                required
                                :aria-invalid="form.errors.coa_port ? 'true' : 'false'"
                                :aria-describedby="form.errors.coa_port ? 'coa_port-error' : undefined"
                                class="w-full px-4 py-2.5 border border-gray-400 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500"
                                :class="{ 'border-red-600': form.errors.coa_port }"
                                placeholder="3799"
                            />
                            <p v-if="form.errors.coa_port" id="coa_port-error" class="mt-1 text-sm text-red-600">
                                {{ form.errors.coa_port }}
                            </p>
                        </div>
                    </div>

                    <div>
                        <label for="coa_secret" class="block text-sm font-medium text-gray-700 mb-1">
                            Shared Secret CoA
                            <span v-if="form.coa_enabled" aria-hidden="true" class="text-red-600">*</span>
                        </label>
                        <div class="flex gap-2">
                            <input
                                id="coa_secret"
                                name="coa_secret"
                                v-model="form.coa_secret"
                                :type="showCoaSecret ? 'text' : 'password'"
                                autocomplete="new-password"
                                :required="form.coa_enabled && !settings.has_coa_secret"
                                :aria-invalid="form.errors.coa_secret ? 'true' : 'false'"
                                :aria-describedby="coaSecretDescribedBy"
                                class="flex-1 px-4 py-2.5 border border-gray-400 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500"
                                :class="{ 'border-red-600': form.errors.coa_secret }"
                                :placeholder="settings.has_coa_secret ? 'Tersimpan terenkripsi (kosongkan jika tetap)' : 'Masukkan shared secret CoA'"
                            />
                            <button
                                type="button"
                                @click="showCoaSecret = !showCoaSecret"
                                :aria-pressed="showCoaSecret ? 'true' : 'false'"
                                class="px-3 py-2 text-sm font-medium text-gray-700 bg-gray-100 hover:bg-gray-200 border border-gray-300 rounded-lg focus-visible:outline-2 focus-visible:outline-blue-600"
                            >
                                {{ showCoaSecret ? 'Sembunyikan' : 'Tampilkan' }}
                            </button>
                        </div>
                        <p id="coa_secret-help" class="mt-1 text-xs text-gray-500">
                            {{ settings.has_coa_secret ? 'Secret CoA saat ini sudah tersimpan terenkripsi. Kosongkan jika tidak ingin mengubah.' : 'Wajib diisi jika CoA aktif.' }}
                        </p>
                        <p v-if="form.errors.coa_secret" id="coa_secret-error" class="mt-1 text-sm text-red-600">
                            {{ form.errors.coa_secret }}
                        </p>
                    </div>
                </fieldset>

                <!-- 3. Layanan & Kebijakan -->
                <fieldset class="space-y-4">
                    <legend class="text-lg font-semibold text-gray-900 border-b border-gray-200 pb-2 w-full">
                        Pengaturan Layanan
                    </legend>

                    <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                        <fieldset>
                            <legend class="block text-sm font-medium text-gray-700 mb-2">
                                Jenis Layanan <span aria-hidden="true" class="text-red-600">*</span>
                            </legend>
                            <div class="space-y-2">
                                <div class="flex items-center">
                                    <input
                                        id="service_type_pppoe"
                                        name="service_type"
                                        v-model="form.service_type"
                                        type="radio"
                                        value="pppoe"
                                        class="h-4 w-4 text-blue-600 border-gray-400 focus:ring-blue-500"
                                    />
                                    <label for="service_type_pppoe" class="ml-2 text-sm text-gray-800 cursor-pointer">
                                        PPPoE
                                    </label>
                                </div>
                                <div class="flex items-center">
                                    <input
                                        id="service_type_hotspot"
                                        name="service_type"
                                        v-model="form.service_type"
                                        type="radio"
                                        value="hotspot"
                                        class="h-4 w-4 text-blue-600 border-gray-400 focus:ring-blue-500"
                                    />
                                    <label for="service_type_hotspot" class="ml-2 text-sm text-gray-800 cursor-pointer">
                                        Hotspot
                                    </label>
                                </div>
                            </div>
                            <p v-if="form.errors.service_type" id="service_type-error" class="mt-1 text-sm text-red-600">
                                {{ form.errors.service_type }}
                            </p>
                        </fieldset>

                        <fieldset>
                            <legend class="block text-sm font-medium text-gray-700 mb-2">
                                Pola Isolir Suspend <span aria-hidden="true" class="text-red-600">*</span>
                            </legend>
                            <div class="space-y-2">
                                <div class="flex items-center">
                                    <input
                                        id="isolation_mode_reject"
                                        name="isolation_mode"
                                        v-model="form.isolation_mode"
                                        type="radio"
                                        value="reject"
                                        class="h-4 w-4 text-blue-600 border-gray-400 focus:ring-blue-500"
                                    />
                                    <label for="isolation_mode_reject" class="ml-2 text-sm text-gray-800 cursor-pointer">
                                        Tolak Login (Auth-Type := Reject)
                                    </label>
                                </div>
                                <div class="flex items-center">
                                    <input
                                        id="isolation_mode_group"
                                        name="isolation_mode"
                                        v-model="form.isolation_mode"
                                        type="radio"
                                        value="group"
                                        class="h-4 w-4 text-blue-600 border-gray-400 focus:ring-blue-500"
                                    />
                                    <label for="isolation_mode_group" class="ml-2 text-sm text-gray-800 cursor-pointer">
                                        Pindah ke Grup Suspended
                                    </label>
                                </div>
                            </div>
                            <p v-if="form.errors.isolation_mode" id="isolation_mode-error" class="mt-1 text-sm text-red-600">
                                {{ form.errors.isolation_mode }}
                            </p>
                        </fieldset>
                    </div>

                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                        <div>
                            <label for="grace_period_days" class="block text-sm font-medium text-gray-700 mb-1">
                                Masa Tenggang / Grace Period (hari) <span aria-hidden="true" class="text-red-600">*</span>
                            </label>
                            <input
                                id="grace_period_days"
                                name="grace_period_days"
                                v-model="form.grace_period_days"
                                type="text"
                                inputmode="numeric"
                                pattern="\d+"
                                required
                                :aria-invalid="form.errors.grace_period_days ? 'true' : 'false'"
                                :aria-describedby="form.errors.grace_period_days ? 'grace_period_days-error' : 'grace_period_days-help'"
                                class="w-full px-4 py-2.5 border border-gray-400 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500"
                                :class="{ 'border-red-600': form.errors.grace_period_days }"
                            />
                            <p id="grace_period_days-help" class="mt-1 text-xs text-gray-500">
                                0 berarti langsung suspend setelah melewati tanggal jatuh tempo.
                            </p>
                            <p v-if="form.errors.grace_period_days" id="grace_period_days-error" class="mt-1 text-sm text-red-600">
                                {{ form.errors.grace_period_days }}
                            </p>
                        </div>

                        <div>
                            <label for="retention_days" class="block text-sm font-medium text-gray-700 mb-1">
                                Retensi Data RADIUS (hari) <span aria-hidden="true" class="text-red-600">*</span>
                            </label>
                            <input
                                id="retention_days"
                                name="retention_days"
                                v-model="form.retention_days"
                                type="text"
                                inputmode="numeric"
                                pattern="\d+"
                                required
                                :aria-invalid="form.errors.retention_days ? 'true' : 'false'"
                                :aria-describedby="form.errors.retention_days ? 'retention_days-error' : 'retention_days-help'"
                                class="w-full px-4 py-2.5 border border-gray-400 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500"
                                :class="{ 'border-red-600': form.errors.retention_days }"
                            />
                            <p id="retention_days-help" class="mt-1 text-xs text-gray-500">
                                Lama penyimpanan akun tertutup sebelum boleh dibersihkan manual lewat CLI.
                            </p>
                            <p v-if="form.errors.retention_days" id="retention_days-error" class="mt-1 text-sm text-red-600">
                                {{ form.errors.retention_days }}
                            </p>
                        </div>
                    </div>
                </fieldset>

                <!-- Action Buttons -->
                <div class="flex flex-col sm:flex-row gap-3 pt-2 border-t border-gray-200">
                    <BaseButton
                        type="submit"
                        variant="primary"
                        size="lg"
                        :loading="form.processing"
                        :disabled="testingConnection"
                        class="flex-1"
                    >
                        Simpan Pengaturan
                    </BaseButton>
                    <BaseButton
                        type="button"
                        variant="secondary"
                        size="lg"
                        :loading="testingConnection"
                        :disabled="form.processing"
                        @click="handleTestConnection"
                        class="flex-1"
                    >
                        Test Koneksi
                    </BaseButton>
                </div>
            </form>

            <!-- Connection Test Results -->
            <section
                v-if="testResults"
                role="status"
                aria-live="polite"
                class="bg-white rounded-lg shadow p-6 space-y-4"
            >
                <h2 class="text-lg font-semibold text-gray-900">Hasil Test Koneksi</h2>

                <ul class="space-y-3">
                    <li class="flex items-start justify-between gap-4 p-3 rounded-lg border" :class="statusBoxClass(testResults.db_connection.ok)">
                        <div>
                            <p class="font-medium text-sm text-gray-900">1. Koneksi Database RADIUS</p>
                            <p class="text-sm text-gray-700 mt-0.5">{{ testResults.db_connection.message }}</p>
                        </div>
                        <span class="px-2.5 py-1 text-xs font-semibold rounded-full shrink-0" :class="badgeClass(testResults.db_connection.ok)">
                            {{ testResults.db_connection.ok ? 'Lolos' : 'Gagal' }}
                        </span>
                    </li>

                    <li class="p-3 rounded-lg border" :class="statusBoxClass(testResults.tables.ok)">
                        <div class="flex items-start justify-between gap-4">
                            <div>
                                <p class="font-medium text-sm text-gray-900">2. Ketersediaan Tabel FreeRADIUS</p>
                                <p class="text-sm text-gray-700 mt-0.5">{{ testResults.tables.message }}</p>
                            </div>
                            <span class="px-2.5 py-1 text-xs font-semibold rounded-full shrink-0" :class="badgeClass(testResults.tables.ok)">
                                {{ testResults.tables.ok ? 'Lolos' : 'Gagal' }}
                            </span>
                        </div>
                        <div class="mt-3 flex flex-wrap gap-2">
                            <span
                                v-for="(exists, tableName) in testResults.tables.items"
                                :key="tableName"
                                class="px-2 py-0.5 text-xs font-medium rounded border"
                                :class="exists ? 'bg-green-100 text-green-800 border-green-300' : 'bg-red-100 text-red-800 border-red-300'"
                            >
                                {{ tableName }}: {{ exists ? 'Ada' : 'Tidak ada' }}
                            </span>
                        </div>
                    </li>

                    <li class="flex items-start justify-between gap-4 p-3 rounded-lg border" :class="statusBoxClass(testResults.coa.ok, testResults.coa.skipped)">
                        <div>
                            <p class="font-medium text-sm text-gray-900">3. Jangkauan MikroTik CoA (UDP)</p>
                            <p class="text-sm text-gray-700 mt-0.5">{{ testResults.coa.message }}</p>
                        </div>
                        <span class="px-2.5 py-1 text-xs font-semibold rounded-full shrink-0" :class="badgeClass(testResults.coa.ok, testResults.coa.skipped)">
                            {{ testResults.coa.skipped ? 'Dilewati' : (testResults.coa.ok ? 'Lolos' : 'Gagal') }}
                        </span>
                    </li>
                </ul>
            </section>
        </div>
    </OwnerLayout>
</template>

<script setup>
import { computed, ref } from 'vue';
import { router, useForm, usePage } from '@inertiajs/vue3';
import OwnerLayout from '../../../Layouts/OwnerLayout.vue';
import BaseButton from '../../../Components/BaseButton.vue';

const props = defineProps({
    stores: { type: Array, default: () => [] },
    currentStore: Object,
    settings: { type: Object, required: true },
});

const page = usePage();
const showDbPassword = ref(false);
const showCoaSecret = ref(false);
const testingConnection = ref(false);

const form = useForm({
    db_host: props.settings.db_host ?? '127.0.0.1',
    db_port: props.settings.db_port ?? 3306,
    db_database: props.settings.db_database ?? 'radius',
    db_username: props.settings.db_username ?? 'radius',
    db_password: '',
    coa_enabled: Boolean(props.settings.coa_enabled),
    coa_host: props.settings.coa_host ?? '127.0.0.1',
    coa_port: props.settings.coa_port ?? 3799,
    coa_secret: '',
    service_type: props.settings.service_type ?? 'pppoe',
    isolation_mode: props.settings.isolation_mode ?? 'reject',
    grace_period_days: props.settings.grace_period_days ?? 0,
    retention_days: props.settings.retention_days ?? 90,
});

const testResults = computed(() => page.props.radiusTestResults || null);

const dbPasswordDescribedBy = computed(() =>
    form.errors.db_password ? 'db_password-help db_password-error' : 'db_password-help'
);

const coaSecretDescribedBy = computed(() =>
    form.errors.coa_secret ? 'coa_secret-help coa_secret-error' : 'coa_secret-help'
);

const handleSubmit = () => {
    form.put(route('settings.radius.update'), {
        preserveScroll: true,
        onSuccess: () => {
            form.db_password = '';
            form.coa_secret = '';
        },
    });
};

const handleTestConnection = () => {
    form.clearErrors();
    testingConnection.value = true;

    router.post(
        route('settings.radius.test'),
        {
            db_host: form.db_host,
            db_port: form.db_port,
            db_database: form.db_database,
            db_username: form.db_username,
            db_password: form.db_password,
            coa_enabled: form.coa_enabled,
            coa_host: form.coa_host,
            coa_port: form.coa_port,
            coa_secret: form.coa_secret,
        },
        {
            preserveScroll: true,
            onError: (errors) => {
                form.setError(errors);
            },
            onFinish: () => {
                testingConnection.value = false;
            },
        }
    );
};

const statusBoxClass = (ok, skipped = false) => {
    if (skipped) return 'bg-gray-50 border-gray-200';
    return ok ? 'bg-green-50 border-green-200' : 'bg-red-50 border-red-200';
};

const badgeClass = (ok, skipped = false) => {
    if (skipped) return 'bg-gray-200 text-gray-700';
    return ok ? 'bg-green-200 text-green-900' : 'bg-red-200 text-red-900';
};
</script>
