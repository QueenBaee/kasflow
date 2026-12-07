<?php

namespace App\Services;

use App\Contracts\RadiusCoaTransport;
use App\Models\Customer;
use App\Models\RadiusSyncLog;
use Illuminate\Support\Facades\DB;

/**
 * Sends RFC 5176 CoA Disconnect-Request packets to MikroTik NAS (UDP 3799).
 */
class MikrotikCoaService
{
    private const CODE_DISCONNECT_REQUEST = 40;
    private const CODE_DISCONNECT_ACK = 41;
    private const CODE_DISCONNECT_NAK = 42;

    private const ATTR_USER_NAME = 1;
    private const ATTR_NAS_IP_ADDRESS = 4;
    private const ATTR_ACCT_SESSION_ID = 44;

    public function __construct(
        private readonly RadiusCoaTransport $transport,
        private readonly ?RadiusSettingsService $settingsService = null
    ) {
    }

    /**
     * Send Disconnect-Request for a customer's active session(s) and record the outcome in radius_sync_logs.
     *
     * @return array{disconnected: bool, code: ?int, message: string}
     */
    public function disconnectCustomer(Customer $customer, ?string $sessionId = null): array
    {
        $coa = ($this->settingsService ?? app(RadiusSettingsService::class))->getCoaConfig();

        if (! $coa['enabled']) {
            return [
                'disconnected' => false,
                'code' => null,
                'message' => 'CoA is disabled in configuration.',
            ];
        }

        $host = $coa['host'];
        $port = $coa['port'];
        $secret = $coa['secret'];
        $timeout = $coa['timeout'];
        $nasIp = $coa['nas_ip'];

        $sessionId ??= $this->findActiveSessionId($customer->service_username);

        $packet = $this->buildDisconnectPacket(
            username: $customer->service_username,
            secret: $secret,
            sessionId: $sessionId,
            nasIp: $nasIp
        );

        $rawResponse = $this->transport->send($host, $port, $packet, $timeout);
        $result = $this->parseResponse($rawResponse);

        RadiusSyncLog::create([
            'store_id' => $customer->store_id,
            'customer_id' => $customer->id,
            'username' => $customer->service_username,
            'operation' => 'coa_disconnect',
            'before_state' => [
                'host' => $host,
                'port' => $port,
                'acct_session_id' => $sessionId,
            ],
            'after_state' => [
                'disconnected' => $result['disconnected'],
                'response_code' => $result['code'],
            ],
            'status' => $result['disconnected'] ? 'success' : 'failed',
            'error_message' => $result['disconnected'] ? null : $result['message'],
            'executed_at' => now(),
        ]);

        return $result;
    }

    public function buildDisconnectPacket(
        string $username,
        string $secret,
        ?string $sessionId = null,
        ?string $nasIp = null,
        ?int $identifier = null
    ): string {
        $attributes = $this->encodeStringAttribute(self::ATTR_USER_NAME, $username);

        if ($sessionId !== null && $sessionId !== '') {
            $attributes .= $this->encodeStringAttribute(self::ATTR_ACCT_SESSION_ID, $sessionId);
        }

        if ($nasIp !== null && filter_var($nasIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $packedIp = inet_pton($nasIp);
            if ($packedIp !== false) {
                $attributes .= pack('CC', self::ATTR_NAS_IP_ADDRESS, 6).$packedIp;
            }
        }

        $identifier ??= random_int(1, 255);
        $length = 20 + strlen($attributes);
        $header = pack('CCn', self::CODE_DISCONNECT_REQUEST, $identifier, $length);
        $zeroAuth = str_repeat("\x00", 16);
        $authenticator = md5($header.$zeroAuth.$attributes.$secret, true);

        return $header.$authenticator.$attributes;
    }

    /**
     * @return array{disconnected: bool, code: ?int, message: string}
     */
    private function parseResponse(?string $rawResponse): array
    {
        if ($rawResponse === null || strlen($rawResponse) < 20) {
            return [
                'disconnected' => false,
                'code' => null,
                'message' => 'No CoA response from MikroTik (timeout or unreachable).',
            ];
        }

        $unpacked = unpack('Ccode/Cidentifier/nlength', substr($rawResponse, 0, 4));
        $code = $unpacked['code'] ?? null;

        return match ($code) {
            self::CODE_DISCONNECT_ACK => [
                'disconnected' => true,
                'code' => $code,
                'message' => 'MikroTik accepted Disconnect-Request (Disconnect-ACK).',
            ],
            self::CODE_DISCONNECT_NAK => [
                'disconnected' => false,
                'code' => $code,
                'message' => 'MikroTik rejected Disconnect-Request (Disconnect-NAK).',
            ],
            default => [
                'disconnected' => false,
                'code' => $code,
                'message' => "Unexpected RADIUS CoA response code: {$code}.",
            ],
        };
    }

    private function encodeStringAttribute(int $type, string $value): string
    {
        $length = 2 + strlen($value);

        return pack('CC', $type, $length).$value;
    }

    private function findActiveSessionId(string $username): ?string
    {
        try {
            return ($this->settingsService ?? app(RadiusSettingsService::class))
                ->connection()
                ->table(config('radius.tables.radacct', 'radacct'))
                ->where('username', $username)
                ->whereNull('acctstoptime')
                ->orderByDesc('acctstarttime')
                ->value('acctsessionid');
        } catch (\Throwable) {
            return null;
        }
    }
}
