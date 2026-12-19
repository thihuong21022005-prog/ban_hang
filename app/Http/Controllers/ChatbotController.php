<?php

namespace App\Http\Controllers;

use App\Models\Furniture;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class ChatbotController extends Controller
{
    public function ask(Request $request)
    {
        $data = $request->validate([
            'message' => 'required|string|max:1000',
        ]);

        if (empty(env('GEMINI_API_KEY'))) {
            return response()->json([
                'reply' => 'Chatbot chưa được cấu hình API key. Vui lòng thêm GEMINI_API_KEY trên server.'
            ], 500);
        }

        $reply = self::generateReply($data['message']);

        if ($reply === null) {
            return response()->json([
                'reply' => 'Xin lỗi, trợ lý AI đang tạm bận. Bạn thử lại sau ít phút nhé!'
            ], 502);
        }

        return response()->json(['reply' => $reply]);
    }

    /**
     * Hàm dùng chung cho cả Chatbot nổi và tự động trả lời trong Livechat
     */
    public static function generateReply(string $userMessage, string $prefix = ''): ?string
    {
        $apiKey = env('GEMINI_API_KEY');
        $model  = env('GEMINI_MODEL', 'gemini-3.5-flash-lite');

        if (empty($apiKey)) {
            return null;
        }

        $endpoint = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent";

        try {
            $products = Furniture::with('variants')
                ->select('id', 'name', 'price', 'quantity')
                ->limit(30)
                ->get()
                ->map(function ($item) {
                    $price = number_format((float) $item->price, 0, ',', '.');
                    $stock = (int) ($item->quantity ?? 0);
                    $line  = "- {$item->name} | Giá: {$price} đ | Tồn kho: {$stock}";

                    if ($item->variants && $item->variants->isNotEmpty()) {
                        $variantTexts = $item->variants->map(function ($v) {
                            if (empty($v->size)) {
                                return null;
                            }

                            $parts = [$v->size];
                            if (isset($v->price) && (float) $v->price > 0) {
                                $parts[] = number_format((float) $v->price, 0, ',', '.') . ' đ';
                            }
                            if (isset($v->quantity)) {
                                $parts[] = 'SL: ' . (int) $v->quantity;
                            }

                            return implode(' - ', $parts);
                        })->filter()->values();

                        if ($variantTexts->isNotEmpty()) {
                            $line .= ' | Kích thước: ' . $variantTexts->implode(', ');
                        }
                    }

                    return $line;
                })
                ->implode("\n");

            $systemPrompt = <<<PROMPT
Bạn là trợ lý tư vấn bán hàng thân thiện của "Shop Giường - Tủ" (hệ thống bán đồ nội thất).
Hãy trả lời ngắn gọn, lịch sự, tự nhiên bằng tiếng Việt.
KHÔNG dùng ký tự định dạng Markdown như ** hay ## trong câu trả lời, chỉ viết văn bản thuần dễ đọc.
Chỉ tư vấn dựa trên danh sách sản phẩm thực tế dưới đây, không tự bịa giá, kích thước hoặc sản phẩm không có. Khi khách hỏi về kích thước hoặc phân loại, hãy liệt kê chính xác các kích thước có sẵn của sản phẩm đó:

{$products}

Nếu khách hỏi về chính sách giao hàng, thanh toán: shop hỗ trợ giao qua GHN và thanh toán COD hoặc MoMo.
Nếu khách hỏi vượt ngoài thông tin có sẵn, hãy báo khách chờ nhân viên hỗ trợ kiểm tra thêm.
PROMPT;

            $response = Http::timeout(20)
                ->withHeaders([
                    'Content-Type'   => 'application/json',
                    'x-goog-api-key' => $apiKey,
                ])
                ->post($endpoint, [
                    'system_instruction' => [
                        'parts' => [['text' => $systemPrompt]],
                    ],
                    'contents' => [
                        [
                            'role'  => 'user',
                            'parts' => [['text' => $userMessage]],
                        ],
                    ],
                ]);

            if (!$response->successful()) {
                Log::error('Gemini Chatbot Error', [
                    'status' => $response->status(),
                    'body'   => $response->body(),
                ]);
                return null;
            }

            $text = trim((string) ($response->json('candidates.0.content.parts.0.text') ?? ''));
            if ($text === '') {
                return null;
            }

            return $prefix . $text;
        } catch (\Throwable $e) {
            Log::error('Gemini Chatbot Exception: ' . $e->getMessage());
            return null;
        }
    }
}