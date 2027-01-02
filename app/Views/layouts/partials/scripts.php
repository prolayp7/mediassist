<script src="https://code.jquery.com/jquery-4.1.0.min.js" integrity="sha256-hjRvPkFLO1JGZFMXGrzdpG6TlsHDyjp4PQeqLWRcMzk=" crossorigin="anonymous"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/jquery-validation@1.23.0/dist/jquery.validate.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/jquery-validation@1.23.0/dist/additional-methods.min.js"></script>
<script src="<?= base_url('assets/js/core/api.js') ?>"></script>
<?php
$authenticatedUser = service('request')->getServer('AUTHENTICATED_USER');
if(is_array($authenticatedUser)){
    echo '<script src="'.base_url('assets/js/core/common.js').'"></script>';
    echo '<script src="'.base_url('assets/vendor/elevenlabs-client.js').'"></script>';
    echo '<script src="'.base_url('assets/js/core/floating-assistant.js').'"></script>';
}
?>

<?= $this->renderSection('scripts') ?>

</body>
</html>