<?= $this->extend('layouts/app') ?>

<?= $this->section('content') ?>

<div class="container-fluid">
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-3">
        <div>
            <h4 class="mb-1">MediAssist Assistant</h4>
            <p class="text-muted mb-0">
                General informational support. This assistant is not a substitute
                for professional medical advice, diagnosis, or treatment.
            </p>
        </div>
        <button type="button" class="btn btn-outline-secondary" id="newConversationButton">
            New conversation
        </button>
    </div>

    <div class="card agent-chat-card shadow-sm">
        <div class="card-body d-flex flex-column">
            <div id="agentPendingActions" class="mb-3"></div>
            <div id="agentConversation"
                 class="agent-conversation"
                 role="log"
                 aria-live="polite"
                 aria-label="Assistant conversation">
                <div class="text-muted small" id="agentWelcome">
                    Ask a general health or MediAssist question.
                </div>
            </div>

            <div id="agentError" class="alert alert-danger d-none mb-3" role="alert"></div>

            <form id="agentMessageForm" autocomplete="off">
                <label for="agentMessage" class="form-label visually-hidden">Message</label>
                <div class="input-group">
                    <textarea id="agentMessage"
                              class="form-control"
                              rows="2"
                              maxlength="4000"
                              placeholder="Type your message..."
                              required></textarea>
                    <button type="submit"
                            id="agentSendButton"
                            class="btn btn-primary"
                            disabled>
                        Send
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<?= $this->endSection() ?>

<?= $this->section('scripts') ?>
<script src="<?= base_url('assets/js/pages/agent/assistant.js') ?>"></script>
<?= $this->endSection() ?>
