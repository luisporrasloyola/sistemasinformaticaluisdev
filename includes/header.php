<?php
require_once __DIR__ . '/security.php';
$user = current_user();
?>
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="<?= e(csrf_token()) ?>">
    <style>#financeNotifCategories .btn,#financeNotifCategories .btn:hover,#financeNotifCategories .btn:focus { font-size:.68rem!important; line-height:1.2; min-height:34px; flex:0 0 auto; white-space:nowrap; padding:.35rem .5rem; border-radius:6px; } tr.finance-notification-highlight > td { background:#eaf3ff!important; box-shadow:inset 0 2px #93c5fd,inset 0 -2px #93c5fd; }</style>
    <title><?= e(APP_NAME) ?></title>
    <link rel="preconnect" href="https://rsms.me">
    <link href="https://rsms.me/inter/inter.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.datatables.net/1.13.8/css/dataTables.bootstrap5.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/@ttskch/select2-bootstrap4-theme@1.5.2/dist/select2-bootstrap4.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" rel="stylesheet">
    <link href="<?= APP_URL ?>/recursos/css/sistema.css?v=<?= filemtime(__DIR__ . '/../recursos/css/sistema.css') ?>" rel="stylesheet">
    <script>window.APP_URL = '<?= APP_URL ?>';</script>
</head>
<body>
<div class="app-shell">
    <?php if ($user): ?>
        <?php require __DIR__ . '/sidebar.php'; ?>
        <div class="sidebar-backdrop" id="sidebarBackdrop"></div>
    <?php endif; ?>
    <main class="app-main <?= $user ? '' : 'auth-main' ?>">
        <?php if ($user): ?>
            <header class="topbar">
                <button class="sidebar-toggle-btn" id="sidebarToggle" type="button" aria-label="Alternar menú"><i class="fa-solid fa-bars"></i></button>
                <div class="topbar-spacer"></div>

                <?php if (current_user_can_module('finanzas.gastos_personal') || (!is_personal_role() && (current_user_can_module('finanzas.depositos_personal') || current_user_can_module('finanzas.pagos_pendientes')))): ?>
                <div class="topbar-notif-container" id="financeNotifContainer">
                    <button class="topbar-notif-btn" id="financeNotifBtn" type="button" aria-label="Notificaciones de Finanzas" aria-expanded="false"><i class="fa-solid fa-coins" aria-hidden="true"></i><span class="topbar-notif-badge" id="financeNotifBadge" style="display:none">0</span></button>
                    <div class="topbar-notif-dropdown" id="financeNotifDropdown"><div class="notif-dropdown-header">Cambios en Finanzas</div><div class="p-2 d-flex flex-wrap gap-1" id="financeNotifCategories"><?php if (current_user_can_module('finanzas.gastos_personal')): ?><button type="button" class="btn btn-sm btn-outline-primary" data-category="gastos">Gastos personales</button><?php endif; ?><?php if (!is_personal_role() && current_user_can_module('finanzas.depositos_personal')): ?><button type="button" class="btn btn-sm btn-outline-primary" data-category="depositos">Depósitos al personal</button><?php endif; ?><?php if (!is_personal_role() && current_user_can_module('finanzas.pagos_pendientes')): ?><button type="button" class="btn btn-sm btn-outline-primary" data-category="pagos">Pagos pendientes</button><?php endif; ?></div><form id="financeNotifSearch" class="p-2 d-flex gap-1" role="search"><input id="financeNotifQuery" class="form-control form-control-sm" type="search" maxlength="80" placeholder="Buscar trabajador o acreedor" aria-label="Buscar trabajador o acreedor"><button class="btn btn-sm btn-outline-primary" type="submit">Buscar</button></form><div class="notif-dropdown-list" id="financeNotifList"><div class="p-3 text-muted">Cargando...</div></div><nav id="financeNotifPagination" class="p-2 justify-content-between align-items-center border-top" aria-label="Páginas de notificaciones" hidden><button type="button" class="btn btn-sm btn-outline-secondary" id="financeNotifPrevious">Anterior</button><small id="financeNotifPage" aria-live="polite">Página 1</small><button type="button" class="btn btn-sm btn-outline-secondary" id="financeNotifNext">Siguiente</button></nav></div>
                </div>
                <script defer src="<?= e(APP_URL) ?>/recursos/js/finanzas_notificaciones.js?v=<?= filemtime(__DIR__ . '/../recursos/js/finanzas_notificaciones.js') ?>"></script>
                <?php endif; ?>
                <?php if (!is_personal_role()): ?>
                <div class="topbar-notif-container" id="obsNotifContainer" hidden>
                    <button class="topbar-notif-btn" id="obsNotifBtn" type="button" aria-label="Observaciones">
                        <i class="fa-solid fa-comment-dots"></i>
                        <span class="topbar-notif-badge" id="obsNotifBadge" style="display: none;">0</span>
                    </button>
                    <div class="topbar-notif-dropdown" id="obsNotifDropdown">
                        <div class="notif-dropdown-header">
                            Observaciones recientes
                        </div>
                        <div class="notif-search-container">
                            <i class="fa-solid fa-magnifying-glass search-icon"></i>
                            <input type="text" id="obsNotifSearchInput" placeholder="Buscar observación...">
                        </div>
                        <div class="obs-notif-source-filter"><button class="active" type="button" data-obs-source="all">Todas</button><button type="button" data-obs-source="personal">Personal</button><button type="button" data-obs-source="maquinaria">Maquinaria</button></div>
                        <div class="notif-dropdown-list" id="obsNotifList">
                            <div class="notif-loading text-center p-3 text-muted">
                                <i class="fa-solid fa-spinner fa-spin me-2"></i>Cargando...
                            </div>
                        </div>
                    </div>
                </div>
                
                <div class="topbar-notif-container" id="notifContainer">
                    <button class="topbar-notif-btn" id="notifBellBtn" type="button" aria-label="Notificaciones">
                        <i class="fa-solid fa-bell"></i>
                        <span class="topbar-notif-badge" id="notifBadge" style="display: none;">0</span>
                    </button>
                    <div class="topbar-notif-dropdown" id="notifDropdown">
                        <div class="notif-dropdown-header">
                            Notificaciones recientes
                        </div>
                        <div class="notif-search-container">
                            <i class="fa-solid fa-magnifying-glass search-icon"></i>
                            <input type="text" id="notifSearchInput" placeholder="Buscar por nombre...">
                        </div>
                        <div class="notif-dropdown-list" id="notifList">
                            <div class="notif-loading text-center p-3 text-muted">
                                <i class="fa-solid fa-spinner fa-spin me-2"></i>Cargando...
                            </div>
                        </div>
                    </div>
                </div>

                <?php endif; ?>

                <div class="topbar-user">
                    <span class="topbar-avatar"><img src="https://images.unsplash.com/photo-1535713875002-d1d0cf377fde?auto=format&fit=crop&w=100&h=100&q=80" alt="Usuario"></span>
                    <div>
                        <strong><?= e($user['name']) ?></strong>
                        <span><?= e($user['email']) ?></span>
                    </div>
                </div>
            </header>
<?php endif; ?>
        <section class="<?= $user ? 'content-wrap' : 'auth-wrap' ?>">


