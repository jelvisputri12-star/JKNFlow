
<!-- Bootstrap JS -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/js/bootstrap.bundle.min.js"></script>

<!-- JavaScript JKNFlow -->
<script src="/JKNFlow/assets/js/script.js"></script>
<?php if (in_array(basename($_SERVER['SCRIPT_FILENAME'] ?? ''), ['dashboard.php', 'queues.php', 'analytics.php', 'reports.php', 'services.php', 'users.php'], true) && basename(dirname($_SERVER['SCRIPT_FILENAME'] ?? '')) === 'admin'): ?>
<script src="/JKNFlow/assets/js/admin-live.js" defer></script>
<?php endif; ?>

</body>
</html>
