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
        $model  = env('GEMINI_MODEL', 'gemini-3.5-flash-lite');

        if (empty($apiKey)) {
            return response()->json([
                'reply' => 'Chatbot chưa được cấu hình API key. Vui lòng thêm GEMINI_API_KEY trên server.'
            ], 500);
        }

        // Lấy danh sách sản phẩm kèm phân loại (kích thước), màu sắc, mô tả
        $products = Furniture::with(['variants', 'colors', 'category'])
            ->select('id', 'category_id', 'name', 'price', 'quantity', 'description')
            ->limit(30)
            ->get()
            ->map(function ($item) {
                $price = number_format((float) $item->price, 0, ',', '.');
                $stock = (int) ($item->quantity ?? 0);
                $line  = "- {$item->name} | Giá: {$price} đ | Tồn kho: {$stock}";

                if ($item->category && !empty($item->category->name)) {
                    $line .= " | Danh mục: {$item->category->name}";
                }

                // Lấy kích thước / phân loại từ bảng variants
                if ($item->variants && $item->variants->isNotEmpty()) {
                    $variantTexts = $item->variants->map(function ($v) {
                        $label = $v->size
                            ?? $v->name
                            ?? $v->label
                            ?? $v->dimension
                            ?? $v->type
                            ?? $v->value
                            ?? $v->title
                            ?? null;

                        if (!$label) {
                            return null;
                        }

                        $parts = [$label];
                        if (isset($v->price) && (float) $v->price > 0) {
                            $parts[] = number_format((float) $v->price, 0, ',', '.') . ' đ';
                        }
                        if (isset($v->quantity)) {
                            $parts[] = 'SL: ' . (int) $v->quantity;
                        } elseif (isset($v->stock)) {
                            $parts[] = 'SL: ' . (int) $v->stock;
                        }

                        return implode(' - ', $parts);
                    })->filter()->values();

                    if ($variantTexts->isNotEmpty()) {
                        $line .= ' | Kích thước/Phân loại: ' . $variantTexts->implode(', ');
                    }
                }

                // Lấy màu sắc nếu có
                if ($item->colors && $item->colors->isNotEmpty()) {
                    $colorTexts = $item->colors->map(function ($c) {
                        return $c->name ?? $c->color_name ?? $c->color ?? null;
                    })->filter()->values();

                    if ($colorTexts->isNotEmpty()) {
                        $line .= ' | Màu sắc: ' . $colorTexts->implode(', ');
                    }
                }

                // Lấy mô tả ngắn nếu có
                if (!empty($item->description)) {
                    $desc = trim(preg_replace('/\s+/', ' ', strip_tags($item->description)));
                    $line .= ' | Mô tả: ' . mb_substr($desc, 0, 120);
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