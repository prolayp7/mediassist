(function () {
    'use strict';

    const form = document.getElementById('agentMessageForm');
    const input = document.getElementById('agentMessage');
    const sendButton = document.getElementById('agentSendButton');
    const newButton = document.getElementById('newConversationButton');
    const conversation = document.getElementById('agentConversation');
    const welcome = document.getElementById('agentWelcome');
    const errorBox = document.getElementById('agentError');
    const pendingContainer =
        document.getElementById('agentPendingActions');

    let conversationId = null;
    let sending = false;

    function appendMessage(role, text) {
        welcome?.remove();

        const row = document.createElement('div');
        row.className = `agent-message agent-message-${role}`;

        const label = document.createElement('div');
        label.className = 'agent-message-label';
        label.textContent = role === 'user' ? 'You' : 'MediAssist';

        const content = document.createElement('div');
        content.className = 'agent-message-content';
        content.textContent = String(text || '');

        row.append(label, content);
        conversation.appendChild(row);
        conversation.scrollTop = conversation.scrollHeight;
    }

    function showError(message) {
        errorBox.textContent = message;
        errorBox.classList.remove('d-none');
    }

    function clearError() {
        errorBox.textContent = '';
        errorBox.classList.add('d-none');
    }

    async function loadPendingActions() {
        if (!pendingContainer) {
            return;
        }
        try {
            const result = await MediAssistAPI.request(
                '/agent/pending-actions'
            );
            pendingContainer.replaceChildren();
            for (const action of
                (Array.isArray(result.data) ? result.data : [])
            ) {
                if (action.status !== 'PENDING_APPROVAL') {
                    continue;
                }
                const card = document.createElement('div');
                card.className = 'alert alert-warning';
                const title = document.createElement('strong');
                title.textContent =
                    action.action_type === 'create_booking_request'
                        ? 'Booking proposal'
                        : 'Cancellation proposal';
                const summary = document.createElement('div');
                summary.className = 'small';
                summary.textContent =
                    JSON.stringify(action.summary || {});
                const expires = document.createElement('div');
                expires.className = 'small text-muted';
                expires.textContent =
                    `Expires: ${action.expires_at || 'unknown'}`;
                card.append(title, summary, expires);

                const buttons = document.createElement('div');
                buttons.className = 'd-flex gap-2 mt-2';
                let submitted = false;
                const approve = document.createElement('button');
                approve.type = 'button';
                approve.className = 'btn btn-primary btn-sm';
                approve.textContent = 'Approve';
                const reject = document.createElement('button');
                reject.type = 'button';
                reject.className = 'btn btn-outline-secondary btn-sm';
                reject.textContent = 'Reject';
                approve.addEventListener('click', async () => {
                    if (submitted) return;
                    submitted = true;
                    approve.disabled = true;
                    reject.disabled = true;
                    try {
                        await MediAssistAPI.request(
                            `/agent/pending-actions/${encodeURIComponent(action.id)}/approve`,
                            { method: 'POST', body: '{}' }
                        );
                        await loadPendingActions();
                    } catch (error) {
                        showError(
                            error.status === 401
                                ? 'Your session has expired.'
                                : 'Unable to approve the action safely.'
                        );
                        submitted = false;
                    }
                });
                reject.addEventListener('click', async () => {
                    if (submitted) return;
                    submitted = true;
                    approve.disabled = true;
                    reject.disabled = true;
                    try {
                        await MediAssistAPI.request(
                            `/agent/pending-actions/${encodeURIComponent(action.id)}/reject`,
                            { method: 'POST', body: '{}' }
                        );
                        await loadPendingActions();
                    } catch (error) {
                        showError(
                            error.status === 401
                                ? 'Your session has expired.'
                                : 'Unable to reject the action safely.'
                        );
                        submitted = false;
                    }
                });
                buttons.append(approve, reject);
                card.append(buttons);
                pendingContainer.appendChild(card);
            }
        } catch (error) {
            if (error.status === 401) {
                window.location.replace('/login');
            }
        }
    }

    function setSending(value) {
        sending = value;
        sendButton.disabled = value || input.value.trim() === '';
        input.disabled = value;
        sendButton.textContent = value ? 'Processing...' : 'Send';
    }

    async function createConversation() {
        clearError();
        setSending(true);

        try {
            const result = await MediAssistAPI.request('/agent/conversations', {
                method: 'POST',
                body: JSON.stringify({
                    channel: 'text',
                    preferred_language: 'en',
                    history_storage_opt_in: false,
                    history_notice_version: null,
                    summary_storage_opt_in: false,
                    summary_notice_version: null
                })
            });
            conversationId = result.data?.conversation_id || null;
            if (!conversationId) {
                throw new Error('The conversation could not be started.');
            }
        } catch (error) {
            if (error.status === 401) {
                window.location.replace('/login');
                return;
            }
            showError(error.message || 'Unable to start a conversation.');
        } finally {
            setSending(false);
        }
    }

    async function submitMessage(event) {
        event.preventDefault();
        if (sending) {
            return;
        }

        const message = input.value.trim();
        if (!message) {
            return;
        }
        if (!conversationId) {
            await createConversation();
            if (!conversationId) {
                return;
            }
        }

        clearError();
        appendMessage('user', message);
        input.value = '';
        setSending(true);

        try {
            const result = await MediAssistAPI.request(
                `/agent/conversations/${encodeURIComponent(conversationId)}/messages`,
                {
                    method: 'POST',
                    body: JSON.stringify({ message })
                }
            );
            appendMessage(
                'assistant',
                result.data?.content || 'No response was returned.'
            );
            if (
                Array.isArray(result.data?.pending_action_ids)
                && result.data.pending_action_ids.length > 0
            ) {
                await loadPendingActions();
            }
        } catch (error) {
            if (error.status === 401) {
                window.location.replace('/login');
                return;
            }
            if (error.status === 429) {
                showError('Too many requests. Please wait before trying again.');
            } else if (error.status === 504) {
                showError('The assistant timed out. Please try again.');
            } else if (error.status === 503) {
                showError('The assistant is not currently enabled for external processing.');
            } else {
                showError(error.message || 'The assistant could not complete the request.');
            }
        } finally {
            setSending(false);
        }
    }

    function resetConversation() {
        conversationId = null;
        conversation.replaceChildren();
        clearError();
        input.value = '';
        const welcomeNode = document.createElement('div');
        welcomeNode.className = 'text-muted small';
        welcomeNode.id = 'agentWelcome';
        welcomeNode.textContent = 'Ask a general health or MediAssist question.';
        conversation.appendChild(welcomeNode);
        createConversation();
    }

    input.addEventListener('input', () => {
        sendButton.disabled = sending || input.value.trim() === '';
    });

    form.addEventListener('submit', submitMessage);
    newButton.addEventListener('click', resetConversation);

    createConversation();
    loadPendingActions();
})();
