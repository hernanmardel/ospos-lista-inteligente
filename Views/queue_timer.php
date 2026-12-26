<script>
(function () {
    // Automatic updates: send queued items in the background, once a minute.
    if (window.listaInteligenteCola) { return; }
    window.listaInteligenteCola = true;
    var url = <?= json_encode(site_url('listainteligente/cola')) ?>;
    function send() {
        if (!window.fetch) { return; }
        fetch(url, { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .catch(function () {});
    }
    setTimeout(send, 5000);
    setInterval(send, 60000);
})();
</script>
