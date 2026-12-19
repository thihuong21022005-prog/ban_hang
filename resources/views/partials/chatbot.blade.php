<div id="ai-chatbot-wrapper" style="position: fixed; bottom: 20px; right: 20px; z-index: 9999; font-family: sans-serif;">
    <div id="ai-chat-box" style="display: none; width: 340px; height: 460px; background: #fff; border-radius: 12px; box-shadow: 0 8px 24px rgba(0,0,0,0.18); flex-direction: column; overflow: hidden; margin-bottom: 12px; border: 1px solid #e5e7eb;">
        <div style="background: #2e2968; color: #fff; padding: 12px 16px; display: flex; justify-content: space-between; align-items: center;">
            <span style="font-weight: 600;">Trợ lý AI • Shop Giường - Tủ</span>
            <button type="button" id="ai-chat-close" style="background: none; border: none; color: #fff; font-size: 18px; cursor: pointer;">×</button>
        </div>

        <div id="ai-chat-messages" style="flex: 1; padding: 12px; overflow-y: auto; background: #f9fafb; display: flex; flex-direction: column; gap: 8px; font-size: 14px;">
            <div style="align-self: flex-start; background: #eef2ff; color: #1f2937; padding: 8px 12px; border-radius: 10px; max-width: 85%;">
                Xin chào! Mình là trợ lý AI. Bạn cần tư vấn giường, tủ hay hỏi giá sản phẩm nào ạ?
            </div>
        </div>

        <form id="ai-chat-form" style="display: flex; border-top: 1px solid #e5e7eb; padding: 8px; gap: 6px; background: #fff;">
            <input type="text" id="ai-chat-input" placeholder="Nhập câu hỏi..." autocomplete="off"
                   style="flex: 1; padding: 8px 10px; border: 1px solid #d1d5db; border-radius: 8px; outline: none; font-size: 14px;">
            <button type="submit" id="ai-chat-send"
                    style="background: #4f46e5; color: #fff; border: none; padding: 8px 14px; border-radius: 8px; cursor: pointer; font-weight: 600;">
                Gửi
            </button>
        </form>
    </div>

    <button type="button" id="ai-chat-toggle"
            style="margin-left: auto; display: flex; align-items: center; gap: 8px; background: #4f46e5; color: #fff; border: none; padding: 12px 18px; border-radius: 999px; box-shadow: 0 4px 14px rgba(79,70,229,0.4); cursor: pointer; font-weight: 600;">
        💬 Hỏi AI
    </button>
</div>

<script>
(function () {
    const toggleBtn = document.getElementById('ai-chat-toggle');
    const closeBtn  = document.getElementById('ai-chat-close');
    const chatBox   = document.getElementById('ai-chat-box');
    const form      = document.getElementById('ai-chat-form');
    const input     = document.getElementById('ai-chat-input');
    const messages  = document.getElementById('ai-chat-messages');
    const sendBtn   = document.getElementById('ai-chat-send');

    function appendMessage(text, isUser) {
        const bubble = document.createElement('div');
        bubble.textContent = text;
        bubble.style.padding = '8px 12px';
        bubble.style.borderRadius = '10px';
        bubble.style.maxWidth = '85%';
        bubble.style.whiteSpace = 'pre-wrap';
        bubble.style.lineHeight = '1.4';
        if (isUser) {
            bubble.style.alignSelf = 'flex-end';
            bubble.style.background = '#4f46e5';
            bubble.style.color = '#fff';
        } else {
            bubble.style.alignSelf = 'flex-start';
            bubble.style.background = '#eef2ff';
            bubble.style.color = '#1f2937';
        }
        messages.appendChild(bubble);
        messages.scrollTop = messages.scrollHeight;
        return bubble;
    }

    toggleBtn.addEventListener('click', () => {
        chatBox.style.display = chatBox.style.display === 'none' ? 'flex' : 'none';
        if (chatBox.style.display === 'flex') input.focus();
    });

    closeBtn.addEventListener('click', () => {
        chatBox.style.display = 'none';
    });

    form.addEventListener('submit', async (e) => {
        e.preventDefault();
        const text = input.value.trim();
        if (!text) return;

        appendMessage(text, true);
        input.value = '';
        sendBtn.disabled = true;
        const loading = appendMessage('Đang suy nghĩ...', false);

        try {
            const res = await fetch('{{ route("chatbot.ask") }}', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': '{{ csrf_token() }}',
                },
                body: JSON.stringify({ message: text }),
            });

            const data = await res.json();
            loading.textContent = data.reply || 'Không nhận được phản hồi.';
        } catch (err) {
            loading.textContent = 'Lỗi kết nối, vui lòng thử lại.';
        } finally {
            sendBtn.disabled = false;
            messages.scrollTop = messages.scrollHeight;
        }
    });
})();
</script>