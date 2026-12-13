<?php
/**
 * views/pages/home.php – landing page for roles that have no administrator pages.
 * Encoder, Window Staff and Reservation Staff land here until their modules exist.
 */
require_once __DIR__ . '/../../app/helpers/helpers.php';

$pageTitle   = 'Home';
$currentPage = 'home';

$modules = [
    ENCODER_ROLE     => 'Inventory',
    WINDOW_ROLE      => 'Queueing and Release',
    RESERVATION_ROLE => 'Reservation',
];
$module = $modules[current_role()] ?? null;
$name   = $_SESSION['full_name'] ?? current_user();

require __DIR__ . '/../components/header.php';
render_page_head('Home');
render_flash();
?>

    <section class="card" style="max-width: 36rem;" aria-labelledby="home-h">
        <div class="card-header"><h2 id="home-h" class="card-heading">Welcome, <?= e($name) ?></h2></div>
        <div class="card-body">
            <p class="mb-2">You are signed in as <strong><?= e(current_role()) ?></strong>.</p>
            <?php if ($module): ?>
                <p class="mb-0">The <?= e($module) ?> module for your role is not available yet. Ask the system administrator when it will be turned on.</p>
            <?php else: ?>
                <p class="mb-0">No pages are available for your role. Ask the system administrator to check your account.</p>
            <?php endif; ?>
        </div>
    </section>

<?php require __DIR__ . '/../components/footer.php'; ?>