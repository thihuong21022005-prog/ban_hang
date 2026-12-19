<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\ChatbotController;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Message;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Carbon\Carbon;
use Exception;

class ChatController extends Controller
{
    private const WORK_START_HOUR = 8;    // 08:00 sáng
    private const WORK_END_HOUR   = 22;   // 22:00 tối
    private const WAIT_SECONDS    = 45;   // Thời gian chờ admin trước khi AI trả lời (giây)

    /**
     * Gửi tin nhắn từ User tới Admin
     */
    public function send(Request $request)
    {
        $messageText = $request->input('message');

        if (empty(trim((string) $messageText))) {
            return response()->json(['error' => 'Nội dung tin nhắn không được để trống'], 400);
        }

        if (!Auth::check()) {
            return response()->json(['error' => 'Vui lòng đăng nhập để gửi tin nhắn!'], 401);
        }

        $userId = Auth::id();
        $admin = User::where('role', 'admin')->first();
        $receiverId = $admin ? $admin->id : 1;

        try {
            $message = Message::create([
                'sender_id'   => $userId,
                'receiver_id' => $receiverId,
                'content'     => $messageText,
                'is_read'     => false,
            ]);

            // Ngoài giờ làm và Admin không đang trực -> AI trả lời luôn
            $adminActive = Cache::get("chat_admin_active_{$userId}", false);
            if (!$adminActive && !$this->isWorkingHours()) {
                $this->tryAutoReply($message, $receiverId, $userId, true);
            }

            return response()->json($message);
        } catch (Exception $e) {
            return response()->json(['error' => 'Không thể gửi tin nhắn: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Lấy lịch sử chat giữa User hiện tại và Admin
     */
    public function getMessages()
    {
        try {
            $userId = Auth::id();

            if (!$userId) {
                return response()->json([]);
            }

            $admin = User::where('role', 'admin')->first();
            $adminId = $admin ? $admin->id : 1;

            $messages = Message::with(['sender', 'receiver'])
                ->where(function ($q) use ($userId, $adminId) {
                    $q->where('sender_id', $userId)
                      ->where('receiver_id', $adminId);
                })
                ->orWhere(function ($q) use ($userId, $adminId) {
                    $q->where('sender_id', $adminId)
                      ->where('receiver_id', $userId);
                })
                ->orderBy('created_at', 'asc')
                ->get();

            // Kiểm tra tin nhắn cuối cùng: nếu khách nhắn mà quá thời gian chờ vẫn chưa có Admin rep -> AI trả lời
            $lastMsg = $messages->last();
            if ($lastMsg && (int) $lastMsg->sender_id === (int) $userId) {
                $adminActive = Cache::get("chat_admin_active_{$userId}", false);
                $isOutOfHours = !$this->isWorkingHours();
                $waitedLongEnough = $lastMsg->created_at
                    && $lastMsg->created_at->diffInSeconds(now()) >= self::WAIT_SECONDS;

                if (!$adminActive && ($isOutOfHours || $waitedLongEnough)) {
                    $botMessage = $this->tryAutoReply($lastMsg, $adminId, $userId, $isOutOfHours);
                    if ($botMessage) {
                        $botMessage->load(['sender', 'receiver']);
                        $messages->push($botMessage);
                    }
                }
            }

            return response()->json($messages);
        } catch (Exception $e) {
            return response()->json(['error' => 'Lỗi tải tin nhắn: ' . $e->getMessage()], 500);
        }
    }

    private function isWorkingHours(): bool
    {
        $hour = Carbon::now('Asia/Ho_Chi_Minh')->hour;
        return $hour >= self::WORK_START_HOUR && $hour < self::WORK_END_HOUR;
    }

    private function tryAutoReply(Message $userMessage, int $adminId, int $userId, bool $isOutOfHours): ?Message
    {
        $repliedKey = "chat_ai_replied_{$userMessage->id}";
        if (Cache::get($repliedKey, false)) {
            return null;
        }

        // Khóa chống gọi Gemini trùng lặp khi trình duyệt poll liên tục mỗi 3 giây
        $lock = Cache::lock("chat_ai_lock_{$userMessage->id}", 20);
        if (!$lock->get()) {
            return null;
        }

        try {
            if (Cache::get($repliedKey, false)) {
                return null;
            }

            $prefix = $isOutOfHours
                ? "[Trợ lý AI • Ngoài giờ làm việc " . self::WORK_START_HOUR . "h-" . self::WORK_END_HOUR . "h]\n"
                : "[Trợ lý AI • Trong lúc chờ nhân viên phản hồi]\n";

            $replyText = ChatbotController::generateReply((string) $userMessage->content, $prefix);
            if ($replyText === null) {
                return null;
            }

            $botMessage = Message::create([
                'sender_id'   => $adminId,
                'receiver_id' => $userId,
                'content'     => $replyText,
                'is_read'     => false,
            ]);

            Cache::put($repliedKey, true, now()->addHours(24));

            return $botMessage;
        } finally {
            $lock->release();
        }
    }
}