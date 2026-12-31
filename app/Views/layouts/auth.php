<?= $this->include('layouts/partials/head') ?>

<body class="auth-page">

    <main class="container">
        <?= $this->renderSection('content') ?>
    </main>

    <?= $this->include('layouts/partials/scripts', [
        'layoutScript' => 'assets/js/core/app.js',
    ]) ?>