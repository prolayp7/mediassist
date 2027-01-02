<?= $this->include('layouts/partials/head') ?>

<body>

    <?= $this->include('layouts/partials/navbar') ?>

    <div class="app-container">

        <?= $this->include('layouts/partials/sidebar') ?>

        <main class="app-main">

            <div class="container-fluid p-4">

                <?= $this->include('layouts/partials/alerts') ?>

                <?= $this->renderSection('content') ?>

            </div>

        </main>

    </div>

    <div id="floatingAssistant"
         class="floating-assistant"
         aria-live="polite">
        <button type="button"
                id="floatingAssistantLauncher"
                class="btn btn-primary floating-assistant-launcher"
                aria-expanded="false"
                aria-controls="floatingAssistantPanel">
            <i class="bi bi-chat-square-text" aria-hidden="true"></i>
            <span class="visually-hidden">Open assistant</span>
        </button>

        <div id="floatingAssistantPanel"
             class="floating-assistant-panel d-none"
             role="dialog"
             aria-label="MediAssist Assistant">
            <div class="floating-assistant-header">
                <div>
                    <strong>Assistant</strong>
                    <div class="small text-muted">AI informational support</div>
                </div>
                <button type="button"
                        id="floatingAssistantClose"
                        class="btn-close"
                        aria-label="Close assistant"></button>
            </div>

            <div class="btn-group w-100 mb-2"
                 role="tablist"
                 aria-label="Assistant mode">
                <button type="button"
                        class="btn btn-outline-primary active"
                        id="floatingTextTab"
                        role="tab"
                        aria-selected="true">
                    Text
                </button>
                <button type="button"
                        class="btn btn-outline-primary"
                        id="floatingVoiceTab"
                        role="tab"
                        aria-selected="false">
                    Voice
                </button>
            </div>

            <div id="floatingTextMode">
                <div id="floatingPendingActions" class="mb-2"></div>
                <div id="floatingTextMessages"
                     class="floating-assistant-messages"
                     role="log"
                     aria-live="polite"></div>
                <form id="floatingTextForm" autocomplete="off">
                    <textarea id="floatingTextInput"
                              class="form-control mb-2"
                              rows="2"
                              maxlength="4000"
                              placeholder="Ask a general question..."
                              required></textarea>
                    <button type="submit"
                            id="floatingTextSend"
                            class="btn btn-primary w-100"
                            disabled>
                        Send
                    </button>
                </form>
            </div>

            <div id="floatingVoiceMode" class="d-none">
                <div class="small text-muted mb-2">
                    This is the MediAssist AI voice assistant. It may provide
                    general information and application guidance. It cannot
                    diagnose conditions or prescribe medications.
                    Microphone access starts only when you press Start.
                </div>
                <div id="floatingVoiceStatus"
                     class="alert alert-secondary py-2 mb-2"
                     role="status">
                    Disconnected
                </div>
                <div id="floatingVoiceTranscript"
                     class="floating-assistant-messages mb-2"
                     role="log"
                     aria-live="polite"></div>
                <div class="d-grid gap-2">
                    <button type="button"
                            id="floatingVoiceStart"
                            class="btn btn-primary">
                        Start conversation
                    </button>
                    <button type="button"
                            id="floatingVoiceMute"
                            class="btn btn-outline-secondary d-none">
                        Mute microphone
                    </button>
                    <button type="button"
                            id="floatingVoiceEnd"
                            class="btn btn-outline-danger d-none">
                        End conversation
                    </button>
                </div>
            </div>

            <div class="floating-assistant-disclaimer small text-muted mt-2">
                Not a substitute for professional medical advice, diagnosis, or treatment.
            </div>
        </div>
    </div>

    <?= $this->include('layouts/partials/footer') ?>

    <?= $this->include('layouts/partials/scripts') ?>