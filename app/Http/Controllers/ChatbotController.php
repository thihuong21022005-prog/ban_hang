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

        $apiKey = env('GEMINI_API_KEY');
        $model  = env('GEMINI_MODEL', 'gemini-4-hydrogen');

        if (empty($apiKey)) {
            return response()->json([
                'reply' => 'Chatbot chưa được cấu hình API key. Vui lòng thêm GEMINI_API_KEY trên server.'
            ], 500);
        }

        // Lấy danh sách sản phẩm thật từ TiDB Cloud để AI tư vấn chính xác
        $products = Furniture::select('id', 'name', 'price', 'quantity')
            ->limit(30)
            ->get()
            ->map(function ($item) {
                $price = number_format((float) $item->price, 0, ',', '.');
                $stock = (int) ($item->quantity ?? 0);
                return "- {$item->name} | Giá: {$price} đ | Tồn kho: {$stock}";
            })
            ->implode("\n");

        $systemPrompt = <<<PROMPT
Bạn là trợ lý tư vấn bán hàng thân thiện của "Shop Giường - Tủ" (hệ thống bán đồ nội thất).
Hãy trả lời ngắn gọn, lịch sự, tự nhiên bằng tiếng Việt.
Chỉ tư vấn dựa trên danh sách sản phẩm thực tế dưới đây, không tự bịa giá hoặc sản phẩm không có:

{$products}

Nếu khách hỏi về chính sách giao hàng, thanh toán: shop hỗ trợ giao qua GHN và thanh toán COD hoặc MoMo.
Nếu khách hỏi vượt ngoài thông tin có sẵn, hãy hướng dẫn khách liên hệ mục "Tin nhắn hỗ trợ".
PROMPT;

        $endpoint = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent";

        try {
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
                            'parts' => [['text' => $data['message']]],
                        ],
                    ],
                ]);

            if (!$response->successful()) {
                Log::error('Gemini Chatbot Error', [
                    'status' => $response->status(),
                    'body'   => $response->body(),
                ]);

                return response()->json([
                    'reply' => 'Xin lỗi, trợ lý AI đang tạm bận. Bạn thử lại sau ít phút nhé!'
                ], 502);
            }

            $reply = $response->json('candidates.0.content.parts.0.text')
                ?? 'Xin lỗi, mình chưa hiểu rõ câu hỏi của bạn.';

            return response()->json(['reply' => trim($reply)]);
        } catch (\Throwable $e) {
            Log::error('Gemini Chatbot Exception: ' . $e->getMessage());

            return response()->json([
                'reply' => 'Không thể kết nối tới trợ lý AI lúc này. Bạn vui lòng thử lại.'
            ], 500);
        }
    }
}