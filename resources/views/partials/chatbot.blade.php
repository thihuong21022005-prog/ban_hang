<div id="ai-chatbot-wrapper"
     style="position: fixed; bottom: {{ auth()->check() ? '95px' : '25px' }}; right: 25px; z-index: 9998; font-family: 'Segoe UI', system-ui, -apple-system, sans-serif;">

    <!-- Khung chat AI -->
    <div id="ai-chat-box"
         style="display: none; width: 340px; height: 450px; background: #fff; border-radius: 16px; box-shadow: 0 12px 30px rgba(0,0,0,0.18); flex-direction: column; overflow: hidden; margin-bottom: 12px; border: 1px solid #e2e8f0;">
        <div style="background: #232057; color: #fff; padding: 13px 16px; display: flex; justify-content: space-between; align-items: center;">
            <span style="font-weight: 600; font-size: 0.95rem;">
                <i class="bi bi-stars me-1 text-warning"></i> Trợ lý AI • Shop Giường - Tủ
            </span>
            <button type="button" id="ai-chat-close"
                    style="background: rgba(255,255,255,0.15); border: none; color: #fff; width: 26px; height: 26px; border-radius: 50%; cursor: pointer; font-weight: bold; line-height: 1;">
                ✕
            </button>
        </div>

        <div id="ai-chat-messages"
             style="flex: 1; padding: 12px; overflow-y: auto; background: #f8fafc; display: flex; flex-direction: column; gap: 8px; font-size: 14px;">
            <div style="align-self: flex-start; background: #eef2ff; color: #1e293b; padding: 8px 12px; border-radius: 12px 12px 12px 2px; max-width: 85%;">
                Xin chào! Mình là trợ lý AI. Bạn cần tư vấn giường, tủ hay hỏi giá sản phẩm nào ạ?
            </div>
        </div>

        <form id="ai-chat-form"
              style="display: flex; border-top: 1px solid #e2e8f0; padding: 8px; gap: 6px; background: #fff;">
            <input type="text" id="ai-chat-input" placeholder="Hỏi về sản phẩm, giá, giao hàng..." autocomplete="off"
                   style="flex: 1; padding: 8px 12px; border: 1px solid #cbd5e1; border-radius: 10px; outline: none; font-size: 14px;">
            <button type="submit" id="ai-chat-send"
                    style="background: #6366f1; color: #fff; border: none; padding: 8px 14px; border-radius: 10px; cursor: pointer; font-weight: 600;">
                <i class="bi bi-send-fill"></i>
            </button>
        </form>
    </div>

    <!-- Nút mở Chatbot AI -->
    <button type="button" id="ai-chat-toggle" title="Hỏi trợ lý AI"
            style="margin-left: auto; display: flex; align-items: center; gap: 8px; background: linear-gradient(135deg, #818cf8, #6366f1); color: #fff; border: none; padding: 11px 18px; border-radius: 999px; box-shadow: 0 8px 20px rgba(99,102,241,0.4); cursor: pointer; font-weight: 600; font-size: 0.9rem;">
        <i class="bi bi-stars"></i> Hỏi AI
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

    function closeLivechatIfOpen() {
        const livechatPopup = document.getElementById('chat-popup');
        const livechatToggle = document.getElementById('chat-toggle');
        if (livechatPopup && !livechatPopup.classList.contains('d-none')) {
            livechatPopup.classList.add('d-none');
            if (livechatToggle) livechatToggle.classList.remove('d-none');
        }
    }

    function appendMessage(text, isUser) {
        const bubble = document.createElement('div');
        bubble.textContent = text;
        bubble.style.padding = '8px 12px';
        bubble.style.maxWidth = '85%';
        bubble.style.whiteSpace = 'pre-wrap';
        bubble.style.lineHeight = '1.45';
        bubble.style.wordBreak = 'break-word';
        if (isUser) {
            bubble.style.alignSelf = 'flex-end';
            bubble.style.background = '#6366f1';
            bubble.style.color = '#fff';
            bubble.style.borderRadius = '12px 12px 2px 12px';
        } else {
            bubble.style.alignSelf = 'flex-start';
            bubble.style.background = '#eef2ff';
            bubble.style.color = '#1e293b';
            bubble.style.borderRadius = '12px 12px 12px 2px';
        }
        messages.appendChild(bubble);
        messages.scrollTop = messages.scrollHeight;
        return bubble;
    }

    toggleBtn.addEventListener('click', () => {
        const isHidden = chatBox.style.display === 'none';
        chatBox.style.display = isHidden ? 'flex' : 'none';
        if (isHidden) {
            closeLivechatIfOpen();
            input.focus();
        }
    });

    closeBtn.addEventListener('click', () => {
        chatBox.style.display = 'none';
    });

    // Tự đóng khung AI khi người dùng bấm mở Livechat
    const livechatToggle = document.getElementById('chat-toggle');
    const sidebarChatBtn = document.getElementById('sidebar-chat-trigger');
    [livechatToggle, sidebarChatBtn].forEach(el => {
        if (el) {
            el.addEventListener('click', () => {
                chatBox.style.display = 'none';
            });
        }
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
            const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '{{ csrf_token() }}';
            const res = await fetch('{{ route("chatbot.ask") }}', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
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