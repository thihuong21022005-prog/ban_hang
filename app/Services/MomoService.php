<?php

namespace App\Services;

use App\Models\Order;
use App\Models\PaymentTransaction;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

class MomoService
{
    /**
     * Tạo yêu cầu thanh toán MoMo
     */
    public function createPayment(Order $order, PaymentTransaction $transaction): array
    {
        $config = config('services.momo', []);

        $endpoint = $config['endpoint'] ?? env('MOMO_ENDPOINT', 'https://test-payment.momo.vn/v2/gateway/api/create');
        $partnerCode = $config['partner_code'] ?? env('MOMO_PARTNER_CODE', '');
        $accessKey = $config['access_key'] ?? env('MOMO_ACCESS_KEY', '');
        $secretKey = $config['secret_key'] ?? env('MOMO_SECRET_KEY', '');
        $requestType = $config['request_type'] ?? env('MOMO_REQUEST_TYPE', 'captureWallet');

        if (empty($partnerCode) || empty($accessKey) || empty($secretKey)) {
            Log::error('MoMo configuration missing');
            return ['message' => 'Thiếu cấu hình thanh toán MoMo.'];
        }

        $baseUrl = rtrim(config('app.url', 'https://ban-hang-nnm3.onrender.com'), '/');

        try {
            $redirectPath = route('user.payment.momo.callback', [], false);
            $ipnPath = route('payment.momo.ipn', [], false);

            $redirectUrl = $baseUrl . '/' . ltrim($redirectPath, '/');
            $ipnUrl = $baseUrl . '/' . ltrim($ipnPath, '/');
        } catch (\Throwable $e) {
            Log::error('MoMo route configuration error', ['error' => $e->getMessage()]);
            return ['message' => 'Không tìm thấy route callback hoặc IPN MoMo.'];
        }

        $orderInfo = 'Thanh toan don hang #' . $order->id;
        $amount = (string) ((int) $order->total_price);

        $orderId = $order->id . '_' . $transaction->id . '_' . bin2hex(random_bytes(5));
        $requestId = (string) (now()->timestamp . $transaction->id);
        $extraData = (string) $order->id;

        $rawHash = 'accessKey=' . $accessKey .
            '&amount=' . $amount .
            '&extraData=' . $extraData .
            '&ipnUrl=' . $ipnUrl .
            '&orderId=' . $orderId .
            '&orderInfo=' . $orderInfo .
            '&partnerCode=' . $partnerCode .
            '&redirectUrl=' . $redirectUrl .
            '&requestId=' . $requestId .
            '&requestType=' . $requestType;

        $signature = hash_hmac('sha256', $rawHash, $secretKey);

        $data = [
            'partnerCode' => $partnerCode,
            'partnerName' => 'Fruit Shop',
            'storeId'     => 'MomoStore',
            'requestId'   => $requestId,
            'amount'      => $amount,
            'orderId'     => $orderId,
            'orderInfo'   => $orderInfo,
            'redirectUrl' => $redirectUrl,
            'ipnUrl'      => $ipnUrl,
            'lang'        => 'vi',
            'extraData'   => $extraData,
            'requestType' => $requestType,
            'signature'   => $signature,
        ];

        $transaction->update([
            'gateway_order_id' => $orderId,
            'request_payload'  => $data,
        ]);

        try {
            $payloadJson = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

            $ch = curl_init($endpoint);

            if ($ch === false) {
                throw new \RuntimeException('Không thể khởi tạo kết nối cURL.');
            }

            $curlOptions = [
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => $payloadJson,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT        => 30,
                CURLOPT_HTTPHEADER     => [
                    'Content-Type: application/json; charset=UTF-8',
                    'Accept: application/json',
                ],
            ];

            $proxy = env('MOMO_PROXY');
            if (!empty($proxy)) {
                $curlOptions[CURLOPT_PROXY] = $proxy;
            }

            curl_setopt_array($ch, $curlOptions);

            $responseBody = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlError = curl_error($ch);
            curl_close($ch);

            if ($responseBody === false) {
                throw new \RuntimeException('cURL error: ' . $curlError);
            }

            $result = json_decode($responseBody, true);

            if (!is_array($result)) {
                Log::error('MoMo invalid response', [
                    'http_code'    => $httpCode,
                    'curl_error'   => $curlError,
                    'body'         => substr($responseBody, 0, 2000),
                    'endpoint'     => $endpoint,
                    'partner_code' => $partnerCode,
                    'request_type' => $requestType,
                ]);

                $result = ['message' => 'MoMo HTTP ' . $httpCode . ': ' . strip_tags($responseBody)];
            }

            if ($httpCode < 200 || $httpCode >= 300) {
                Log::error('MoMo HTTP request failed', [
                    'http_code'        => $httpCode,
                    'order_id'         => $order->id,
                    'gateway_order_id' => $orderId,
                    'message'          => $result['message'] ?? null,
                ]);
            }

            if (isset($result['resultCode']) && (string) $result['resultCode'] !== '0') {
                Log::warning('MoMo payment rejected', [
                    'resultCode' => $result['resultCode'],
                    'message'    => $result['message'] ?? null,
                    'order_id'   => $order->id,
                ]);
            }
        } catch (\Throwable $e) {
            Log::error('MoMo Create Payment Exception', [
                'order_id' => $order->id,
                'error'    => $e->getMessage(),
            ]);

            $result = ['message' => 'Lỗi kết nối MoMo: ' . $e->getMessage()];
        }

        $transaction->update([
            'response_payload' => $result,
            'result_code'      => isset($result['resultCode']) ? (int) $result['resultCode'] : null,
            'message'          => $result['message'] ?? null,
            'status'           => !empty($result['payUrl']) ? 'initiated' : 'failed',
        ]);

        return $result;
    }

    /**
     * Kiểm tra thanh toán thành công
     */
    public function isSuccessful(array $payload): bool
    {
        return (string) ($payload['resultCode'] ?? '') === '0';
    }

    /**
     * Đánh dấu thanh toán thành công
     */
    public function markPaid(PaymentTransaction $transaction, array $payload): void
    {
        $transaction->update([
            'transaction_id'   => $payload['transId'] ?? null,
            'result_code'      => (int) ($payload['resultCode'] ?? 0),
            'message'          => $payload['message'] ?? null,
            'response_payload' => $payload,
            'status'           => 'paid',
            'paid_at'          => Carbon::now(),
        ]);
    }

    /**
     * Đánh dấu thanh toán thất bại
     */
    public function markFailed(PaymentTransaction $transaction, array $payload): void
    {
        $transaction->update([
            'transaction_id'   => $payload['transId'] ?? null,
            'result_code'      => isset($payload['resultCode']) ? (int) $payload['resultCode'] : null,
            'message'          => $payload['message'] ?? null,
            'response_payload' => $payload,
            'status'           => 'failed',
        ]);
    }

    /**
     * Kiểm tra phản hồi thành công và chữ ký hợp lệ
     */
    public function isValidSuccessfulResponse(array $payload): bool
    {
        return $this->isValidResponse($payload) && $this->isSuccessful($payload);
    }

    /**
     * Xác minh chữ ký phản hồi MoMo
     */
    public function isValidResponse(array $payload): bool
    {
        if (!isset($payload['signature'])) {
            return false;
        }

        $config = config('services.momo', []);
        $accessKey = $config['access_key'] ?? env('MOMO_ACCESS_KEY', '');
        $secretKey = $config['secret_key'] ?? env('MOMO_SECRET_KEY', '');

        $rawHash = 'accessKey=' . $accessKey .
            '&amount=' . ($payload['amount'] ?? '') .
            '&extraData=' . ($payload['extraData'] ?? '') .
            '&message=' . ($payload['message'] ?? '') .
            '&orderId=' . ($payload['orderId'] ?? '') .
            '&orderInfo=' . ($payload['orderInfo'] ?? '') .
            '&orderType=' . ($payload['orderType'] ?? '') .
            '&partnerCode=' . ($payload['partnerCode'] ?? '') .
            '&payType=' . ($payload['payType'] ?? '') .
            '&requestId=' . ($payload['requestId'] ?? '') .
            '&responseTime=' . ($payload['responseTime'] ?? '') .
            '&resultCode=' . ($payload['resultCode'] ?? '') .
            '&transId=' . ($payload['transId'] ?? '');

        $expectedSignature = hash_hmac('sha256', $rawHash, $secretKey);

        return hash_equals($expectedSignature, (string) $payload['signature']);
    }

    /**
     * Lấy ID đơn hàng từ extraData
     */
    public function orderId(array $payload): ?int
    {
        $orderId = $payload['extraData'] ?? null;
        return is_numeric($orderId) ? (int) $orderId : null;
    }
}