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

    <?= $this->include('layouts/partials/footer') ?>

    <?= $this->include('layouts/partials/scripts', [
        'layoutScript' => 'assets/js/core/common.js',
    ]) ?>