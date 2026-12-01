// 5F制覇特典：手札のDOM並べ替え・スート別一括選択
window.sortHand = function () {
    const container = document.getElementById('handArea');
    if (!container) return;
    const cards = Array.from(container.querySelectorAll('.card-label'));
    const suitOrder = { SPADE: 1, DIAMOND: 2, HEART: 3, CLUB: 4, JOKER: 5 };

    cards.sort((a, b) => {
        const suitA = suitOrder[a.dataset.suit] || 9;
        const suitB = suitOrder[b.dataset.suit] || 9;
        if (suitA !== suitB) return suitA - suitB;
        return parseInt(a.dataset.rank, 10) - parseInt(b.dataset.rank, 10);
    });

    cards.forEach((card, index) => {
        card.style.animation = 'none';
        void card.offsetHeight;
        card.style.animation = `card-draw 0.3s ease-out forwards ${index * 0.03}s`;
        container.appendChild(card);
    });
};

window.selectAllBySuit = function (targetSuit) {
    const container = document.getElementById('handArea');
    if (!container) return;
    container.querySelectorAll('.card-label').forEach((card) => {
        const checkbox = card.querySelector('input[type="checkbox"]');
        if (checkbox) {
            checkbox.checked = (card.dataset.suit === targetSuit || card.dataset.suit === 'JOKER');
        }
    });
};

document.addEventListener('DOMContentLoaded', () => {
    let winRedirectTimer = null;

    const scheduleWinRedirect = () => {
        const winRedirect = document.getElementById('winRedirect');
        if (!winRedirect || winRedirectTimer !== null) return;
        winRedirectTimer = window.setTimeout(() => {
            window.location.href = winRedirect.value;
        }, 1500);
    };

    scheduleWinRedirect();

    // 非同期フォーム送信（.wrap 差し替え ＋ PRGフォールバック）
    document.addEventListener('submit', async (e) => {
        const form = e.target;
        if (!form.closest('.wrap')) return;
        if (form.hasAttribute('data-no-ajax')) return;

        const submitter = e.submitter;
        e.preventDefault();

        const formData = new FormData(form);
        if (submitter && submitter.name) {
            formData.append(submitter.name, submitter.value);
        }

        const actionBtns = form.querySelectorAll('button, input[type="submit"]');
        actionBtns.forEach((btn) => { btn.disabled = true; });

        const isPass = submitter && submitter.value === 'pass';
        const isPlay = submitter && submitter.value === 'play';
        if (isPass || isPlay) {
            const checkedInputs = form.querySelectorAll('input[name="cards[]"]:checked');
            checkedInputs.forEach((input) => {
                const label = input.closest('.card-label');
                if (label) {
                    if (isPass) label.classList.add('card-anim-pass');
                    if (isPlay) label.classList.add('card-anim-play');
                }
            });
            await new Promise((resolve) => setTimeout(resolve, 300));
        }

        try {
            const targetUrl = form.getAttribute('action') || window.location.href;
            const res = await fetch(targetUrl, {
                method: 'POST',
                body: formData,
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
            });

            if (!res.ok) {
                throw new Error('通信エラーが発生しました');
            }

            if (res.redirected) {
                window.location.href = res.url;
                return;
            }

            const html = await res.text();
            const parser = new DOMParser();
            const doc = parser.parseFromString(html, 'text/html');

            const newWrap = doc.querySelector('.wrap');
            const currentWrap = document.querySelector('.wrap');

            if (newWrap && currentWrap) {
                currentWrap.innerHTML = newWrap.innerHTML;
                winRedirectTimer = null;
                scheduleWinRedirect();
            } else {
                window.location.reload();
            }
        } catch (err) {
            console.error('通信失敗:', err);
            if (submitter && submitter.name && !form.querySelector(`input[type="hidden"][name="${submitter.name}"]`)) {
                const hidden = document.createElement('input');
                hidden.type = 'hidden';
                hidden.name = submitter.name;
                hidden.value = submitter.value;
                form.appendChild(hidden);
            }
            form.submit();
        }
    });

    // ルール確認モーダル・ターン詳細チャットモーダルの開閉制御（イベント委譲）
    document.addEventListener('click', (e) => {
        if (e.target.closest('#openRuleBtn')) {
            const m = document.getElementById('ruleModal');
            if (m) m.style.display = 'flex';
        }
        if (e.target.closest('#closeRuleBtn') || e.target.id === 'ruleModal') {
            const m = document.getElementById('ruleModal');
            if (m) m.style.display = 'none';
        }

        const chatTrigger = e.target.closest('.btn-chat-trigger');
        if (chatTrigger) {
            const turn = chatTrigger.getAttribute('data-turn');
            const chatData = chatTrigger.nextElementSibling;
            const chatTitle = document.getElementById('chatModalTitle');
            const chatBody = document.getElementById('chatModalBody');
            const chatModal = document.getElementById('chatModal');

            if (chatData && chatData.classList.contains('chat-data-html') && chatTitle && chatBody && chatModal) {
                chatTitle.innerText = `💬 Turn ${turn} の詳細`;
                chatBody.innerHTML = chatData.innerHTML;
                chatModal.style.display = 'flex';
                chatBody.scrollTop = 0;
            }
        }
        if (e.target.closest('#closeChatBtn') || e.target.id === 'chatModal') {
            const m = document.getElementById('chatModal');
            if (m) m.style.display = 'none';
        }
    });

    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') {
            const ruleModal = document.getElementById('ruleModal');
            const chatModal = document.getElementById('chatModal');
            if (ruleModal) ruleModal.style.display = 'none';
            if (chatModal) chatModal.style.display = 'none';
        }
    });
});
