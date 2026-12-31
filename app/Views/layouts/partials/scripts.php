<!-- <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script> -->

<script src="https://code.jquery.com/jquery-4.1.0.min.js" integrity="sha256-hjRvPkFLO1JGZFMXGrzdpG6TlsHDyjp4PQeqLWRcMzk=" crossorigin="anonymous"></script>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

<script src="https://cdn.jsdelivr.net/npm/jquery-validation@1.23.0/dist/jquery.validate.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/jquery-validation@1.23.0/dist/additional-methods.min.js"></script>
<script src="<?= base_url('assets/js/core/api.js') ?>"></script>
<?php if (! empty($layoutScript)): ?>
<script src="<?= base_url($layoutScript) ?>"></script>
<?php endif ?>

<?= $this->renderSection('scripts') ?>

</body>
</html>