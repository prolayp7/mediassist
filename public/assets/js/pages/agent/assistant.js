(function () {
    'use strict';

    const form = document.getElementById('agentMessageForm');
    const input = document.getElementById('agentMessage');
    const sendButton = document.getElementById('agentSendButton');
    const newButton = document.getElementById('newConversationButton');
    const conversation = document.getElementById('agentConversation');
    const welcome = document.getElementById('agentWelcome');
    const errorBox = document.getElementById('agentError');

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
})();
