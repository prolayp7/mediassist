(function () {
    'use strict';

    const launcher = document.getElementById('floatingAssistantLauncher');
    const panel = document.getElementById('floatingAssistantPanel');
    const closeButton = document.getElementById('floatingAssistantClose');
    const textTab = document.getElementById('floatingTextTab');
    const voiceTab = document.getElementById('floatingVoiceTab');
    const textMode = document.getElementById('floatingTextMode');
    const voiceMode = document.getElementById('floatingVoiceMode');

    if (!launcher || !panel) {
        return;
    }

    let textConversationId = null;
    let textSending = false;
    let voiceConversation = null;
    let providerConversationId = null;
    let localVoiceConversationId = null;
    let voiceStarting = false;
    let microphoneMuted = false;
    let providerBindingInProgress = false;
    let providerBindingVerified = false;
    let pendingActionsContainer = null;

    function togglePanel(open) {
        panel.classList.toggle('d-none', !open);
        launcher.setAttribute('aria-expanded', open ? 'true' : 'false');
        if (open) {
            loadPendingActions();
        }
    }

    function selectMode(mode) {
        const voice = mode === 'voice';
        textMode.classList.toggle('d-none', voice);
        voiceMode.classList.toggle('d-none', !voice);
        textTab.classList.toggle('active', !voice);
        voiceTab.classList.toggle('active', voice);
        textTab.setAttribute('aria-selected', voice ? 'false' : 'true');
        voiceTab.setAttribute('aria-selected', voice ? 'true' : 'false');
    }

    launcher.addEventListener('click', () => {
        togglePanel(panel.classList.contains('d-none'));
    });
    closeButton?.addEventListener('click', () => togglePanel(false));
    textTab?.addEventListener('click', () => selectMode('text'));
    voiceTab?.addEventListener('click', () => selectMode('voice'));

    const textMessages = document.getElementById('floatingTextMessages');
    const textForm = document.getElementById('floatingTextForm');
    const textInput = document.getElementById('floatingTextInput');
    const textSend = document.getElementById('floatingTextSend');
    pendingActionsContainer =
        document.getElementById('floatingPendingActions');

    async function loadPendingActions() {
        if (!pendingActionsContainer) {
            return;
        }
        try {
            const result = await MediAssistAPI.request(
                '/agent/pending-actions'
            );
            const actions = Array.isArray(result.data)
                ? result.data
                : [];
            pendingActionsContainer.replaceChildren();
            for (const action of actions) {
                if (
                    !['PENDING_APPROVAL','APPROVED','EXECUTING',
                        'RECONCILIATION_REQUIRED']
                        .includes(action.status)
                ) {
                    continue;
                }
                const card = document.createElement('div');
                card.className = 'alert alert-warning py-2';
                const title = document.createElement('strong');
                title.textContent =
                    action.action_type === 'create_booking_request'
                        ? 'Booking proposal'
                        : 'Cancellation proposal';
                const details = document.createElement('div');
                details.className = 'small';
                details.textContent = JSON.stringify(action.summary || {});
                const expiry = document.createElement('div');
                expiry.className = 'small text-muted';
                expiry.textContent =
                    `Expires: ${action.expires_at || 'unknown'}`;
                card.append(title, details, expiry);

                if (action.status === 'PENDING_APPROVAL') {
                    const buttons = document.createElement('div');
                    buttons.className = 'd-flex gap-2 mt-2';
                    let submitted = false;
                    const approve = document.createElement('button');
                    approve.type = 'button';
                    approve.className = 'btn btn-primary btn-sm';
                    approve.textContent = 'Approve';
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
                            if (error.status === 401) {
                                window.location.replace('/login');
                                return;
                            }
                            details.textContent =
                                'The action could not be executed safely.';
                        } finally {
                            submitted = false;
                        }
                    });
                    const reject = document.createElement('button');
                    reject.type = 'button';
                    reject.className = 'btn btn-outline-secondary btn-sm';
                    reject.textContent = 'Reject';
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
                            if (error.status === 401) {
                                window.location.replace('/login');
                                return;
                            }
                            details.textContent =
                                'The action could not be rejected safely.';
                        } finally {
                            submitted = false;
                        }
                    });
                    buttons.append(approve, reject);
                    card.append(buttons);
                }
                pendingActionsContainer.appendChild(card);
            }
        } catch (error) {
            if (error.status === 401) {
                window.location.replace('/login');
            }
        }
    }

    function appendTextMessage(role, text) {
        const row = document.createElement('div');
        row.className = 'floating-text-message';
        const label = document.createElement('strong');
        label.textContent = role === 'user' ? 'You: ' : 'Assistant: ';
        const body = document.createTextNode(String(text || ''));
        row.append(label, body);
        textMessages.appendChild(row);
        textMessages.scrollTop = textMessages.scrollHeight;
    }

    async function ensureTextConversation() {
        if (textConversationId) {
            return true;
        }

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
        textConversationId = result.data?.conversation_id || null;
        return Boolean(textConversationId);
    }

    textInput?.addEventListener('input', () => {
        textSend.disabled = textSending || textInput.value.trim() === '';
    });

    textForm?.addEventListener('submit', async event => {
        event.preventDefault();
        if (textSending) {
            return;
        }

        const message = textInput.value.trim();
        if (!message) {
            return;
        }

        textSending = true;
        textSend.disabled = true;
        textSend.textContent = 'Processing...';
        appendTextMessage('user', message);
        textInput.value = '';

        try {
            await ensureTextConversation();
            const result = await MediAssistAPI.request(
                `/agent/conversations/${encodeURIComponent(textConversationId)}/messages`,
                {
                    method: 'POST',
                    body: JSON.stringify({ message })
                }
            );
            appendTextMessage(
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
            appendTextMessage(
                'assistant',
                error.status === 504
                    ? 'The assistant timed out. Please try again.'
                    : 'The assistant could not complete the request safely.'
            );
        } finally {
            textSending = false;
            textSend.textContent = 'Send';
            textSend.disabled = textInput.value.trim() === '';
        }
    });

    const voiceStatus = document.getElementById('floatingVoiceStatus');
    const voiceTranscript = document.getElementById('floatingVoiceTranscript');
    const voiceStart = document.getElementById('floatingVoiceStart');
    const voiceMute = document.getElementById('floatingVoiceMute');
    const voiceEnd = document.getElementById('floatingVoiceEnd');

    function setVoiceStatus(message, variant) {
        voiceStatus.className =
            `alert alert-${variant || 'secondary'} py-2 mb-2`;
        voiceStatus.textContent = message;
    }

    function appendVoiceTranscript(role, text) {
        const row = document.createElement('div');
        row.className = 'floating-text-message';
        const label = document.createElement('strong');
        label.textContent = role === 'user' ? 'You: ' : 'Assistant: ';
        row.append(label, document.createTextNode(String(text || '')));
        voiceTranscript.appendChild(row);
        voiceTranscript.scrollTop = voiceTranscript.scrollHeight;
    }

    async function closeLocalVoiceSession() {
        if (!localVoiceConversationId) {
            return;
        }

        const conversationId = localVoiceConversationId;
        localVoiceConversationId = null;
        try {
            await MediAssistAPI.request(
                `/agent/voice/sessions/${encodeURIComponent(conversationId)}/close`,
                { method: 'POST', body: '{}' }
            );
        } catch (error) {
            if (error.status === 401) {
                window.location.replace('/login');
            }
        }
    }

    async function endVoiceSession(safeReset) {
        if (voiceConversation) {
            const activeConversation = voiceConversation;
            voiceConversation = null;
            try {
                await activeConversation.endSession();
            } catch (_) {
            }
        }

        await closeLocalVoiceSession();
        providerConversationId = null;
        providerBindingInProgress = false;
        providerBindingVerified = false;
        microphoneMuted = false;
        voiceStart.classList.remove('d-none');
        voiceMute.classList.add('d-none');
        voiceEnd.classList.add('d-none');
        setVoiceStatus(
            safeReset ? 'Disconnected' : 'Voice conversation ended',
            'secondary'
        );
    }

    voiceStart?.addEventListener('click', async () => {
        if (voiceStarting || voiceConversation) {
            return;
        }
        voiceStarting = true;
        voiceStart.disabled = true;
        setVoiceStatus('Requesting microphone and connecting...', 'warning');

        try {
            if (!window.ElevenLabsClient?.Conversation) {
                throw new Error('SDK unavailable');
            }
            if (
                !navigator.mediaDevices
                || typeof navigator.mediaDevices.getUserMedia !== 'function'
            ) {
                setVoiceStatus(
                    'Microphone is unavailable in this browser.',
                    'danger'
                );
                voiceStarting = false;
                voiceStart.disabled = false;
                return;
            }

            try {
                const preflightStream =
                    await navigator.mediaDevices.getUserMedia({ audio: true });
                preflightStream.getTracks().forEach(track => track.stop());
            } catch (microphoneError) {
                if (
                    microphoneError?.name === 'NotAllowedError'
                    || microphoneError?.name === 'SecurityError'
                ) {
                    setVoiceStatus(
                        'Microphone permission was denied.',
                        'danger'
                    );
                } else if (
                    microphoneError?.name === 'NotFoundError'
                    || microphoneError?.name === 'DevicesNotFoundError'
                ) {
                    setVoiceStatus(
                        'No microphone was found.',
                        'danger'
                    );
                } else {
                    setVoiceStatus(
                        'Microphone could not be started.',
                        'danger'
                    );
                }
                voiceStarting = false;
                voiceStart.disabled = false;
                return;
            }

            const result = await MediAssistAPI.request(
                '/agent/voice/sessions',
                {
                    method: 'POST',
                    body: JSON.stringify({
                        preferred_language: 'en',
                        voice_processing_notice_acknowledged: true,
                        voice_processing_notice_version:
                            'voice-processing-baseline-1',
                        history_storage_opt_in: false
                    })
                }
            );

            localVoiceConversationId =
                result.data?.conversation_id || null;
            const conversationToken =
                result.data?.conversation_token || null;
            if (!localVoiceConversationId || !conversationToken) {
                throw new Error('Invalid voice session response');
            }

            setVoiceStatus('Connecting...', 'warning');
            voiceConversation =
                await window.ElevenLabsClient.Conversation.startSession({
                    conversationToken,
                    connectionType: 'webrtc',
                    onConnect: async props => {
                        if (
                            providerBindingInProgress
                            || providerBindingVerified
                        ) {
                            return;
                        }
                        providerConversationId =
                            typeof props?.conversationId === 'string'
                                ? props.conversationId
                                : null;
                        if (
                            !providerConversationId
                            || !localVoiceConversationId
                        ) {
                            setVoiceStatus(
                                'Voice connection could not be verified.',
                                'danger'
                            );
                            await endVoiceSession(false);
                            return;
                        }

                        try {
                            providerBindingInProgress = true;
                            await MediAssistAPI.request(
                                `/agent/voice/sessions/${encodeURIComponent(
                                    localVoiceConversationId
                                )}/bind`,
                                {
                                    method: 'POST',
                                    body: JSON.stringify({
                                        provider_conversation_id:
                                            providerConversationId
                                    })
                                }
                            );
                            setVoiceStatus(
                                'Connected. Listening...',
                                'success'
                            );
                            providerBindingVerified = true;
                            voiceMute.classList.remove('d-none');
                            voiceEnd.classList.remove('d-none');
                            voiceStart.classList.add('d-none');
                        } catch (error) {
                            if (error.status === 401) {
                                window.location.replace('/login');
                                return;
                            }
                            setVoiceStatus(
                                'Voice connection could not be verified.',
                                'danger'
                            );
                            await endVoiceSession(false);
                        } finally {
                            providerBindingInProgress = false;
                        }
                    },
                    onDisconnect: () => {
                        voiceConversation = null;
                        providerConversationId = null;
                        providerBindingInProgress = false;
                        providerBindingVerified = false;
                        closeLocalVoiceSession();
                        voiceMute.classList.add('d-none');
                        voiceEnd.classList.add('d-none');
                        voiceStart.classList.remove('d-none');
                        setVoiceStatus('Disconnected', 'secondary');
                    },
                    onStatusChange: data => {
                        if (data.status === 'connecting') {
                            setVoiceStatus('Connecting...', 'warning');
                        } else if (data.status === 'disconnecting') {
                            setVoiceStatus('Disconnecting...', 'warning');
                        }
                    },
                    onModeChange: data => {
                        if (data.mode === 'speaking') {
                            setVoiceStatus('Speaking...', 'info');
                        } else if (data.mode === 'listening') {
                            setVoiceStatus('Listening...', 'success');
                        }
                    },
                    onMessage: data => {
                        appendVoiceTranscript(
                            data.role === 'user' ? 'user' : 'assistant',
                            data.message
                        );
                    },
                    onError: () => {
                        setVoiceStatus(
                            'Voice connection error',
                            'danger'
                        );
                    }
                });
        } catch (error) {
            if (error.status === 401) {
                window.location.replace('/login');
                return;
            }
            if (error.status === 503) {
                setVoiceStatus(
                    'Voice processing is not currently enabled.',
                    'warning'
                );
            } else if (error.status === 403) {
                setVoiceStatus(
                    'You do not have permission to use voice.',
                    'danger'
                );
            } else {
                setVoiceStatus(
                    'Unable to start the voice conversation.',
                    'danger'
                );
            }
            await closeLocalVoiceSession();
        } finally {
            voiceStarting = false;
            voiceStart.disabled = false;
        }
    });

    voiceMute?.addEventListener('click', () => {
        if (!voiceConversation) {
            return;
        }
        microphoneMuted = !microphoneMuted;
        voiceConversation.setMicMuted(microphoneMuted);
        voiceMute.textContent = microphoneMuted
            ? 'Unmute microphone'
            : 'Mute microphone';
    });

    voiceEnd?.addEventListener('click', () => {
        endVoiceSession(false);
    });

    window.addEventListener('mediassist:logout', () => {
        endVoiceSession(true);
    });
    window.addEventListener('beforeunload', () => {
        if (voiceConversation) {
            voiceConversation.endSession().catch(() => {});
        }
    });
})();
