<?php
$currentPath = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '');
$dashboardActive = str_contains($currentPath, '/panel.php') || str_ends_with($currentPath, '/index.php');
$personalOpen = str_ends_with($currentPath, '/modulos/aliados/personal.php');
$controlPersonalOpen = (!$personalOpen && str_contains($currentPath, '/modulos/aliados/')) || str_contains($currentPath, '/modulos/control_personal/');
$requisitosOpen = $personalOpen || str_contains($currentPath, '/modulos/requisitos/');
$maquinariaOpen = str_contains($currentPath, '/modulos/maquinaria/');
$empresaOpen = str_contains($currentPath, '/modulos/empresa/');
$clientesOpen = str_contains($currentPath, '/modulos/clientes/');
$clientesInformacionOpen = str_ends_with($currentPath, '/modulos/clientes/informacion.php');
$clientesPmiOpen = str_ends_with($currentPath, '/modulos/clientes/pmi.php');
$clientesProyectosOpen = str_ends_with($currentPath, '/modulos/clientes/informacion_proyectos.php');
$comprasOpen = str_contains($currentPath, '/modulos/compras/');
$comprasRegistroOpen = str_ends_with($currentPath, '/modulos/compras/registro.php');
$cobranzasOpen = str_contains($currentPath, '/modulos/cobranzas/');
$cobranzasValorizacionOpen = str_ends_with($currentPath, '/modulos/cobranzas/valorizacion.php');
$finanzasOpen = str_contains($currentPath, '/modulos/finanzas/');
$finanzasGastosOpen = str_ends_with($currentPath, '/modulos/finanzas/gastos_personal.php');
$finanzasDepositosOpen = str_ends_with($currentPath, '/modulos/finanzas/depositos_personal.php');
$finanzasPagosPendientesOpen = str_ends_with($currentPath, '/modulos/finanzas/pagos_pendientes.php');
$empresaMaquirentaOpen = str_contains($currentPath, '/modulos/empresa_maquirenta/');
$redaccionOpen = str_contains($currentPath, '/modulos/redaccion/');
$redaccionIngresoOpen = str_ends_with($currentPath, '/modulos/redaccion/correo_ingreso.php');
$redaccionRetiroOpen = str_ends_with($currentPath, '/modulos/redaccion/correo_retiro.php');
$redaccionPernocteOpen = str_ends_with($currentPath, '/modulos/redaccion/correo_pernocte.php');
$redaccionWhatsappOpen = str_ends_with($currentPath, '/modulos/redaccion/whatsapp.php');
$empresaMaquirentaDashboardOpen = str_ends_with($currentPath, '/modulos/empresa_maquirenta/dashboard.php');
$valorizacionesOpen = str_ends_with($currentPath, '/modulos/empresa_maquirenta/valorizaciones.php');
$ventanillaOpen = str_ends_with($currentPath, '/modulos/empresa_maquirenta/informes.php') || str_ends_with($currentPath, '/modulos/empresa_maquirenta/charla_preoperacional.php') || str_ends_with($currentPath, '/modulos/empresa_maquirenta/pms.php') || str_ends_with($currentPath, '/modulos/empresa_maquirenta/permiso_trabajo.php') || str_ends_with($currentPath, '/modulos/empresa_maquirenta/parada_planta.php') || str_ends_with($currentPath, '/modulos/empresa_maquirenta/audios_charla.php') || str_ends_with($currentPath, '/modulos/empresa_maquirenta/participacion_pms.php');
$santaRosaOpen = str_ends_with($currentPath, '/modulos/empresa_maquirenta/informes_santa_rosa.php') || str_ends_with($currentPath, '/modulos/empresa_maquirenta/charla_preoperacional_santa_rosa.php') || str_ends_with($currentPath, '/modulos/empresa_maquirenta/pms_santa_rosa.php') || str_ends_with($currentPath, '/modulos/empresa_maquirenta/permiso_trabajo_santa_rosa.php') || str_ends_with($currentPath, '/modulos/empresa_maquirenta/parada_planta_santa_rosa.php') || str_ends_with($currentPath, '/modulos/empresa_maquirenta/audios_charla_santa_rosa.php') || str_ends_with($currentPath, '/modulos/empresa_maquirenta/participacion_pms_santa_rosa.php');
$formatosOpen = str_ends_with($currentPath, '/modulos/empresa_maquirenta/formatos.php');
$fotocheksOpen = str_ends_with($currentPath, '/modulos/empresa_maquirenta/fotocheks.php');
$formatoPersonalOpen = str_ends_with($currentPath, '/modulos/empresa_maquirenta/personal.php') || str_ends_with($currentPath, '/modulos/empresa_maquirenta/formulario_personal.php');
$formatoPmiOpen = str_ends_with($currentPath, '/modulos/empresa_maquirenta/pmi_individual.php');
$pmsOpen = str_ends_with($currentPath, '/modulos/empresa_maquirenta/pms.php');
$permisoTrabajoOpen = str_ends_with($currentPath, '/modulos/empresa_maquirenta/permiso_trabajo.php');
$paradaPlantaOpen = str_ends_with($currentPath, '/modulos/empresa_maquirenta/parada_planta.php');
$audiosCharlaOpen = str_ends_with($currentPath, '/modulos/empresa_maquirenta/audios_charla.php');
$participacionPmsOpen = str_ends_with($currentPath, '/modulos/empresa_maquirenta/participacion_pms.php');
$pmsSantaRosaOpen = str_ends_with($currentPath, '/modulos/empresa_maquirenta/pms_santa_rosa.php');
$permisoTrabajoSantaRosaOpen = str_ends_with($currentPath, '/modulos/empresa_maquirenta/permiso_trabajo_santa_rosa.php');
$paradaPlantaSantaRosaOpen = str_ends_with($currentPath, '/modulos/empresa_maquirenta/parada_planta_santa_rosa.php');
$audiosCharlaSantaRosaOpen = str_ends_with($currentPath, '/modulos/empresa_maquirenta/audios_charla_santa_rosa.php');
$participacionPmsSantaRosaOpen = str_ends_with($currentPath, '/modulos/empresa_maquirenta/participacion_pms_santa_rosa.php');
$usuarioOpen = str_contains($currentPath, '/modulos/usuario/');
$configuracionOpen = str_contains($currentPath, '/modulos/configuracion/');
$isAdmin = is_admin();
?>
<aside class="sidebar" id="sidebar">
    <div class="brand sidebar-brand">
        <img class="sidebar-brand-logo" src="<?= e(APP_URL) ?>/img/logolife_transparente.webp" alt="Logo Life Maquinarias" width="36" height="36">
        <div class="brand-copy">
            <div class="brand-title">Life</div>
            <small>Maquinarias</small>
        </div>
    </div>
    <div class="nav-caption">Menú principal</div>
    <nav class="nav flex-column sidebar-menu">
        <?php if ($isAdmin): ?>
            <a class="nav-link <?= $dashboardActive ? 'active' : '' ?>" href="<?= APP_URL ?>/panel.php"><i class="fa-solid fa-house"></i><span>Dashboard</span></a>
        <?php endif; ?>

        <?php if ($isAdmin || is_personal_role()): ?>
        <button class="nav-link nav-parent <?= $controlPersonalOpen ? 'active' : 'collapsed' ?>" type="button" data-bs-toggle="collapse" data-bs-target="#controlPersonalMenu" aria-expanded="<?= $controlPersonalOpen ? 'true' : 'false' ?>" aria-controls="controlPersonalMenu">
            <i class="fa-solid fa-people-group"></i><span>Control de personal</span><i class="fa-solid fa-chevron-down nav-caret"></i>
        </button>
        <div class="collapse <?= $controlPersonalOpen ? 'show' : '' ?>" id="controlPersonalMenu">
            <div class="submenu">
                <?php if ($isAdmin): ?>
                    <a class="nav-link sub-link" href="<?= APP_URL ?>/modulos/control_personal/dashboard_asistencia.php"><i class="fa-solid fa-chart-line"></i><span>Dashboard de asistencia</span></a>
                    <a class="nav-link sub-link" href="<?= APP_URL ?>/modulos/control_personal/calendario_laboral.php"><i class="fa-solid fa-calendar-days"></i><span>Calendario laboral</span></a>
                    <a class="nav-link sub-link" href="<?= APP_URL ?>/modulos/control_personal/horarios.php"><i class="fa-solid fa-clock"></i><span>Plantillas de horarios</span></a>
                    <a class="nav-link sub-link" href="<?= APP_URL ?>/modulos/control_personal/puntos_marcacion.php"><i class="fa-solid fa-location-dot"></i><span>Lugares de marcación</span></a>
                    <a class="nav-link sub-link" href="<?= APP_URL ?>/modulos/control_personal/asignaciones.php"><i class="fa-solid fa-user-check"></i><span>Asignaciones</span></a>
                    <a class="nav-link sub-link" href="<?= APP_URL ?>/modulos/control_personal/proyectos.php"><i class="fa-solid fa-users"></i><span>Clientes</span></a>
                    <a class="nav-link sub-link" href="<?= APP_URL ?>/modulos/control_personal/programacion_personal.php"><i class="fa-solid fa-calendar-plus"></i><span>Calendario y programación de jornadas</span></a>
                <?php endif; ?>
                <?php if (is_personal_role() && current_user_can_module('control_personal.dashboard')): ?>
                    <a class="nav-link sub-link" href="<?= APP_URL ?>/modulos/control_personal/dashboard_asistencia.php"><i class="fa-solid fa-chart-line"></i><span>Dashboard de asistencia</span></a>
                <?php endif; ?>
                <a class="nav-link sub-link" href="<?= APP_URL ?>/modulos/control_personal/control_asistencia.php"><i class="fa-solid fa-camera"></i><span>Control de asistencia</span></a>
                <?php if (is_personal_role() && current_user_can_module('control_personal.reporte_asistencias')): ?>
                    <a class="nav-link sub-link" href="<?= APP_URL ?>/modulos/control_personal/reporte_asistencias.php"><i class="fa-solid fa-clipboard-check"></i><span>Reporte de asistencias</span></a>
                <?php endif; ?>
                <?php if ($isAdmin): ?>
                    <a class="nav-link sub-link" href="<?= APP_URL ?>/modulos/control_personal/reportes.php"><i class="fa-solid fa-file-export"></i><span>Reporte de marcaciones</span></a>
                    <a class="nav-link sub-link" href="<?= APP_URL ?>/modulos/control_personal/reporte_asistencias.php"><i class="fa-solid fa-clipboard-check"></i><span>Reporte de asistencias</span></a>
                    <a class="nav-link sub-link" href="<?= APP_URL ?>/modulos/control_personal/control_horas_extras.php"><i class="fa-solid fa-business-time"></i><span>Control de horas extras</span></a>
                    <a class="nav-link sub-link" href="<?= APP_URL ?>/modulos/aliados/control_asistencia.php"><i class="fa-solid fa-calendar-check"></i><span>Control de asistencia_old</span></a>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>

        <?php if (is_personal_role()): ?>
            <button class="nav-link nav-parent <?= $cobranzasOpen ? 'active' : 'collapsed' ?>" type="button" data-bs-toggle="collapse" data-bs-target="#cobranzasMenuPersonal" aria-expanded="<?= $cobranzasOpen ? 'true' : 'false' ?>" aria-controls="cobranzasMenuPersonal">
                <i class="fa-solid fa-money-bill-transfer"></i><span>Cobranzas</span><i class="fa-solid fa-chevron-down nav-caret"></i>
            </button>
            <div class="collapse <?= $cobranzasOpen ? 'show' : '' ?>" id="cobranzasMenuPersonal"><div class="submenu">
                <a class="nav-link sub-link <?= $cobranzasValorizacionOpen ? 'active' : '' ?>" href="<?= APP_URL ?>/modulos/cobranzas/valorizacion.php"><i class="fa-solid fa-file-invoice-dollar"></i><span>Valorización</span></a>
            </div></div>
            <?php if (current_user_can_module('finanzas.gastos_personal')): ?>
                <button class="nav-link nav-parent <?= $finanzasOpen ? 'active' : 'collapsed' ?>" type="button" data-bs-toggle="collapse" data-bs-target="#finanzasMenuPersonal" aria-expanded="<?= $finanzasOpen ? 'true' : 'false' ?>" aria-controls="finanzasMenuPersonal">
                    <i class="fa-solid fa-coins"></i><span>Finanzas</span><i class="fa-solid fa-chevron-down nav-caret"></i>
                </button>
                <div class="collapse <?= $finanzasOpen ? 'show' : '' ?>" id="finanzasMenuPersonal"><div class="submenu">
                    <a class="nav-link sub-link <?= $finanzasGastosOpen ? 'active' : '' ?>" href="<?= APP_URL ?>/modulos/finanzas/gastos_personal.php"><i class="fa-solid fa-receipt"></i><span>Gastos de personal</span></a>
                    <a class="nav-link sub-link <?= $finanzasDepositosOpen ? 'active' : '' ?>" href="<?= APP_URL ?>/modulos/finanzas/depositos_personal.php"><i class="fa-solid fa-money-bill-transfer"></i><span>Depósitos al personal</span></a>
                </div></div>
            <?php endif; ?>
            <?php if (current_user_can_module('requisitos')): ?>
                <button class="nav-link nav-parent <?= $requisitosOpen ? 'active' : 'collapsed' ?>" type="button" data-bs-toggle="collapse" data-bs-target="#requisitosMenuPersonal" aria-expanded="<?= $requisitosOpen ? 'true' : 'false' ?>">
                    <i class="fa-solid fa-folder-open"></i><span>Requisitos</span><i class="fa-solid fa-chevron-down nav-caret"></i>
                </button>
                <div class="collapse <?= $requisitosOpen ? 'show' : '' ?>" id="requisitosMenuPersonal"><div class="submenu">
                    <?php if (current_user_can_module('control_personal.personal')): ?><a class="nav-link sub-link <?= $personalOpen ? 'active' : '' ?>" href="<?= APP_URL ?>/modulos/aliados/personal.php"><i class="fa-solid fa-users"></i><span>Datos generales</span></a><?php endif; ?>
                    <?php if (current_user_can_module('requisitos.pmi_individual')): ?><a class="nav-link sub-link" href="<?= APP_URL ?>/modulos/requisitos/pmi_individual.php"><i class="fa-solid fa-file-shield"></i><span>PMI Personal</span></a><?php endif; ?>
                </div></div>
            <?php endif; ?>

            <?php if (current_user_can_module('empresa_maquirenta')): ?>
                <button class="nav-link nav-parent <?= $empresaMaquirentaOpen ? 'active' : 'collapsed' ?>" type="button" data-bs-toggle="collapse" data-bs-target="#empresaMaquirentaMenuPersonal" aria-expanded="<?= $empresaMaquirentaOpen ? 'true' : 'false' ?>">
                    <i class="fa-solid fa-building-circle-check"></i><span>Empresa Maquirenta</span><i class="fa-solid fa-chevron-down nav-caret"></i>
                </button>
                <div class="collapse <?= $empresaMaquirentaOpen ? 'show' : '' ?>" id="empresaMaquirentaMenuPersonal"><div class="submenu">
                    <?php if (current_user_can_module('empresa_maquirenta.personal')): ?><a class="nav-link sub-link <?= $formatoPersonalOpen ? 'active' : '' ?>" href="<?= APP_URL ?>/modulos/empresa_maquirenta/personal.php"><i class="fa-solid fa-users"></i><span>Personal</span></a><?php endif; ?>
                    <?php if (current_user_can_module('empresa_maquirenta.pmi_individual')): ?><a class="nav-link sub-link <?= $formatoPmiOpen ? 'active' : '' ?>" href="<?= APP_URL ?>/modulos/empresa_maquirenta/pmi_individual.php"><i class="fa-solid fa-file-shield"></i><span>PMI Individual</span></a><?php endif; ?>
                </div></div>
            <?php endif; ?>
        <?php endif; ?>

        <?php if ($isAdmin): ?>
            <button class="nav-link nav-parent <?= $requisitosOpen ? 'active' : 'collapsed' ?>" type="button" data-bs-toggle="collapse" data-bs-target="#requisitosMenu" aria-expanded="<?= $requisitosOpen ? 'true' : 'false' ?>" aria-controls="requisitosMenu">
                <i class="fa-solid fa-folder-open"></i><span>Requisitos</span><i class="fa-solid fa-chevron-down nav-caret"></i>
            </button>
            <div class="collapse <?= $requisitosOpen ? 'show' : '' ?>" id="requisitosMenu">
                <div class="submenu">
                    <a class="nav-link sub-link" href="<?= APP_URL ?>/modulos/aliados/personal.php"><i class="fa-solid fa-users"></i><span>Datos generales</span></a>
                    <a class="nav-link sub-link" href="<?= APP_URL ?>/modulos/requisitos/pmi_individual.php"><i class="fa-solid fa-file-shield"></i><span>PMI Personal</span></a>
                    <a class="nav-link sub-link" href="<?= APP_URL ?>/modulos/requisitos/pmi_masivo.php"><i class="fa-solid fa-file-import"></i><span>Requisito PMI Masivo</span></a>
                </div>
            </div>

            <button class="nav-link nav-parent <?= $maquinariaOpen ? 'active' : 'collapsed' ?>" type="button" data-bs-toggle="collapse" data-bs-target="#maquinariaMenu" aria-expanded="<?= $maquinariaOpen ? 'true' : 'false' ?>" aria-controls="maquinariaMenu">
                <i class="fa-solid fa-truck-pickup"></i><span>Maquinaria</span><i class="fa-solid fa-chevron-down nav-caret"></i>
            </button>
            <div class="collapse <?= $maquinariaOpen ? 'show' : '' ?>" id="maquinariaMenu">
                <div class="submenu">
                    <a class="nav-link sub-link" href="<?= APP_URL ?>/modulos/maquinaria/dashboard.php"><i class="fa-solid fa-chart-pie"></i><span>Dashboard</span></a>
                    <a class="nav-link sub-link" href="<?= APP_URL ?>/modulos/maquinaria/datos_generales.php"><i class="fa-solid fa-clipboard-list"></i><span>Datos generales</span></a>
                    <a class="nav-link sub-link" href="<?= APP_URL ?>/modulos/maquinaria/documentos.php"><i class="fa-solid fa-file-lines"></i><span>PMI Maquinarias</span></a>
                </div>
            </div>

            <button class="nav-link nav-parent <?= $empresaOpen ? 'active' : 'collapsed' ?>" type="button" data-bs-toggle="collapse" data-bs-target="#empresaMenu" aria-expanded="<?= $empresaOpen ? 'true' : 'false' ?>" aria-controls="empresaMenu">
                <i class="fa-solid fa-building"></i><span>Empresa</span><i class="fa-solid fa-chevron-down nav-caret"></i>
            </button>
            <div class="collapse <?= $empresaOpen ? 'show' : '' ?>" id="empresaMenu">
                <div class="submenu">
                    <a class="nav-link sub-link" href="<?= APP_URL ?>/modulos/empresa/datos_generales.php"><i class="fa-solid fa-address-card"></i><span>Datos generales</span></a>
                    <a class="nav-link sub-link" href="<?= APP_URL ?>/modulos/empresa/documentos.php"><i class="fa-solid fa-file-lines"></i><span>Documentos</span></a>
                    <a class="nav-link sub-link" href="<?= APP_URL ?>/modulos/empresa/seguridad.php"><i class="fa-solid fa-shield-halved"></i><span>Seguridad</span></a>
                    <a class="nav-link sub-link" href="<?= APP_URL ?>/modulos/empresa/calidad.php"><i class="fa-solid fa-award"></i><span>Calidad</span></a>
                    <a class="nav-link sub-link" href="<?= APP_URL ?>/modulos/empresa/medio_ambiente.php"><i class="fa-solid fa-leaf"></i><span>Medio ambiente</span></a>
                </div>
            </div>

            <button class="nav-link nav-parent <?= $clientesOpen ? 'active' : 'collapsed' ?>" type="button" data-bs-toggle="collapse" data-bs-target="#clientesMenu" aria-expanded="<?= $clientesOpen ? 'true' : 'false' ?>" aria-controls="clientesMenu">
                <i class="fa-solid fa-address-book"></i><span>Clientes</span><i class="fa-solid fa-chevron-down nav-caret"></i>
            </button>
            <div class="collapse <?= $clientesOpen ? 'show' : '' ?>" id="clientesMenu">
                <div class="submenu">
                    <a class="nav-link sub-link <?= $clientesInformacionOpen ? 'active' : '' ?>" href="<?= APP_URL ?>/modulos/clientes/informacion.php"><i class="fa-solid fa-address-card"></i><span>Información de clientes</span></a>
                    <a class="nav-link sub-link <?= $clientesPmiOpen ? 'active' : '' ?>" href="<?= APP_URL ?>/modulos/clientes/pmi.php"><i class="fa-solid fa-file-shield"></i><span>PMI Clientes</span></a>
                    <a class="nav-link sub-link <?= $clientesProyectosOpen ? 'active' : '' ?>" href="<?= APP_URL ?>/modulos/clientes/informacion_proyectos.php"><i class="fa-solid fa-folder-open"></i><span>Información de proyectos</span></a>
                </div>
            </div>

            <button class="nav-link nav-parent <?= $comprasOpen ? 'active' : 'collapsed' ?>" type="button" data-bs-toggle="collapse" data-bs-target="#comprasMenu" aria-expanded="<?= $comprasOpen ? 'true' : 'false' ?>" aria-controls="comprasMenu">
                <i class="fa-solid fa-cart-shopping"></i><span>Compras</span><i class="fa-solid fa-chevron-down nav-caret"></i>
            </button>
            <div class="collapse <?= $comprasOpen ? 'show' : '' ?>" id="comprasMenu"><div class="submenu">
                <a class="nav-link sub-link <?= $comprasRegistroOpen ? 'active' : '' ?>" href="<?= APP_URL ?>/modulos/compras/registro.php"><i class="fa-solid fa-file-invoice"></i><span>Registro de compras</span></a>
            </div></div>

            <button class="nav-link nav-parent <?= $cobranzasOpen ? 'active' : 'collapsed' ?>" type="button" data-bs-toggle="collapse" data-bs-target="#cobranzasMenu" aria-expanded="<?= $cobranzasOpen ? 'true' : 'false' ?>" aria-controls="cobranzasMenu">
                <i class="fa-solid fa-money-bill-transfer"></i><span>Cobranzas</span><i class="fa-solid fa-chevron-down nav-caret"></i>
            </button>
            <div class="collapse <?= $cobranzasOpen ? 'show' : '' ?>" id="cobranzasMenu">
                <div class="submenu">
                    <a class="nav-link sub-link <?= $cobranzasValorizacionOpen ? 'active' : '' ?>" href="<?= APP_URL ?>/modulos/cobranzas/valorizacion.php"><i class="fa-solid fa-file-invoice-dollar"></i><span>Valorización</span></a>
                </div>
            </div>

            <button class="nav-link nav-parent <?= $finanzasOpen ? 'active' : 'collapsed' ?>" type="button" data-bs-toggle="collapse" data-bs-target="#finanzasMenu" aria-expanded="<?= $finanzasOpen ? 'true' : 'false' ?>" aria-controls="finanzasMenu">
                <i class="fa-solid fa-coins"></i><span>Finanzas</span><i class="fa-solid fa-chevron-down nav-caret"></i>
            </button>
            <div class="collapse <?= $finanzasOpen ? 'show' : '' ?>" id="finanzasMenu"><div class="submenu">
                <a class="nav-link sub-link <?= $finanzasGastosOpen ? 'active' : '' ?>" href="<?= APP_URL ?>/modulos/finanzas/gastos_personal.php"><i class="fa-solid fa-receipt"></i><span>Gastos de personal</span></a>
                <a class="nav-link sub-link <?= $finanzasDepositosOpen ? 'active' : '' ?>" href="<?= APP_URL ?>/modulos/finanzas/depositos_personal.php"><i class="fa-solid fa-money-bill-transfer"></i><span>Depósitos al personal</span></a>
                <a class="nav-link sub-link <?= $finanzasPagosPendientesOpen ? 'active' : '' ?>" href="<?= APP_URL ?>/modulos/finanzas/pagos_pendientes.php"><i class="fa-solid fa-clock"></i><span>Pagos pendientes</span></a>
            </div></div>

            <button class="nav-link nav-parent <?= $empresaMaquirentaOpen ? 'active' : 'collapsed' ?>" type="button" data-bs-toggle="collapse" data-bs-target="#empresaMaquirentaMenu" aria-expanded="<?= $empresaMaquirentaOpen ? 'true' : 'false' ?>" aria-controls="empresaMaquirentaMenu">
                <i class="fa-solid fa-building-circle-check"></i><span>Empresa Maquirenta</span><i class="fa-solid fa-chevron-down nav-caret"></i>
            </button>
            <div class="collapse <?= $empresaMaquirentaOpen ? 'show' : '' ?>" id="empresaMaquirentaMenu">
                <div class="submenu">
                    <a class="nav-link sub-link <?= $empresaMaquirentaDashboardOpen ? 'active' : '' ?>" href="<?= APP_URL ?>/modulos/empresa_maquirenta/dashboard.php"><i class="fa-solid fa-chart-pie"></i><span>Dashboard</span></a>
                    <a class="nav-link sub-link" href="<?= APP_URL ?>/modulos/empresa_maquirenta/datos_generales.php"><i class="fa-solid fa-address-card"></i><span>Datos generales</span></a>
                    <a class="nav-link sub-link <?= $valorizacionesOpen ? 'active' : '' ?>" href="<?= APP_URL ?>/modulos/empresa_maquirenta/valorizaciones.php"><i class="fa-solid fa-file-invoice-dollar"></i><span>Valorizaciones</span></a>
                    <button class="nav-link sub-link nav-parent <?= $ventanillaOpen ? 'active' : 'collapsed' ?>" type="button" data-bs-toggle="collapse" data-bs-target="#ventanillaMenu" aria-expanded="<?= $ventanillaOpen ? 'true' : 'false' ?>" aria-controls="ventanillaMenu"><i class="fa-solid fa-file-lines"></i><span>Central Térmica Ventanilla</span><i class="fa-solid fa-chevron-down nav-caret"></i></button>
                    <div class="collapse <?= $ventanillaOpen ? 'show' : '' ?>" id="ventanillaMenu"><div class="submenu ms-3"><a class="nav-link sub-link" href="<?= APP_URL ?>/modulos/empresa_maquirenta/informes.php"><i class="fa-solid fa-chart-column"></i><span>Informes</span></a><a class="nav-link sub-link" href="<?= APP_URL ?>/modulos/empresa_maquirenta/charla_preoperacional.php"><i class="fa-solid fa-person-chalkboard"></i><span>Charla preoperacional</span></a><a class="nav-link sub-link <?= $pmsOpen ? 'active' : '' ?>" href="<?= APP_URL ?>/modulos/empresa_maquirenta/pms.php"><i class="fa-solid fa-file-invoice"></i><span>PMS</span></a><a class="nav-link sub-link <?= $permisoTrabajoOpen ? 'active' : '' ?>" href="<?= APP_URL ?>/modulos/empresa_maquirenta/permiso_trabajo.php"><i class="fa-solid fa-file-signature"></i><span>Permiso de trabajo</span></a><a class="nav-link sub-link <?= $paradaPlantaOpen ? 'active' : '' ?>" href="<?= APP_URL ?>/modulos/empresa_maquirenta/parada_planta.php"><i class="fa-solid fa-industry"></i><span>Parada de Planta</span></a><a class="nav-link sub-link <?= $audiosCharlaOpen ? 'active' : '' ?>" href="<?= APP_URL ?>/modulos/empresa_maquirenta/audios_charla.php"><i class="fa-solid fa-headphones"></i><span>Audios de Charla</span></a><a class="nav-link sub-link <?= $participacionPmsOpen ? 'active' : '' ?>" href="<?= APP_URL ?>/modulos/empresa_maquirenta/participacion_pms.php"><i class="fa-solid fa-file-circle-check"></i><span>Participación de PMS</span></a></div></div>
                    <button class="nav-link sub-link nav-parent <?= $santaRosaOpen ? 'active' : 'collapsed' ?>" type="button" data-bs-toggle="collapse" data-bs-target="#santaRosaMenu" aria-expanded="<?= $santaRosaOpen ? 'true' : 'false' ?>" aria-controls="santaRosaMenu"><i class="fa-solid fa-shield-halved"></i><span>Central Térmica Santa Rosa</span><i class="fa-solid fa-chevron-down nav-caret"></i></button>
                    <div class="collapse <?= $santaRosaOpen ? 'show' : '' ?>" id="santaRosaMenu"><div class="submenu ms-3"><a class="nav-link sub-link" href="<?= APP_URL ?>/modulos/empresa_maquirenta/informes_santa_rosa.php"><i class="fa-solid fa-chart-column"></i><span>Informes</span></a><a class="nav-link sub-link" href="<?= APP_URL ?>/modulos/empresa_maquirenta/charla_preoperacional_santa_rosa.php"><i class="fa-solid fa-person-chalkboard"></i><span>Charla preoperacional</span></a><a class="nav-link sub-link <?= $pmsSantaRosaOpen ? 'active' : '' ?>" href="<?= APP_URL ?>/modulos/empresa_maquirenta/pms_santa_rosa.php"><i class="fa-solid fa-file-invoice"></i><span>PMS</span></a><a class="nav-link sub-link <?= $permisoTrabajoSantaRosaOpen ? 'active' : '' ?>" href="<?= APP_URL ?>/modulos/empresa_maquirenta/permiso_trabajo_santa_rosa.php"><i class="fa-solid fa-file-signature"></i><span>Permiso de trabajo</span></a><a class="nav-link sub-link <?= $paradaPlantaSantaRosaOpen ? 'active' : '' ?>" href="<?= APP_URL ?>/modulos/empresa_maquirenta/parada_planta_santa_rosa.php"><i class="fa-solid fa-industry"></i><span>Parada de Planta</span></a><a class="nav-link sub-link <?= $audiosCharlaSantaRosaOpen ? 'active' : '' ?>" href="<?= APP_URL ?>/modulos/empresa_maquirenta/audios_charla_santa_rosa.php"><i class="fa-solid fa-headphones"></i><span>Audios de Charla</span></a><a class="nav-link sub-link <?= $participacionPmsSantaRosaOpen ? 'active' : '' ?>" href="<?= APP_URL ?>/modulos/empresa_maquirenta/participacion_pms_santa_rosa.php"><i class="fa-solid fa-file-circle-check"></i><span>Participación de PMS</span></a></div></div>
                    <a class="nav-link sub-link <?= $formatosOpen ? 'active' : '' ?>" href="<?= APP_URL ?>/modulos/empresa_maquirenta/formatos.php"><i class="fa-solid fa-file-invoice"></i><span>Formatos</span></a>
                    <?php if ($isAdmin || current_user_can_module('empresa_maquirenta.personal')): ?><a class="nav-link sub-link <?= $formatoPersonalOpen ? 'active' : '' ?>" href="<?= APP_URL ?>/modulos/empresa_maquirenta/personal.php"><i class="fa-solid fa-users"></i><span>Personal</span></a><?php endif; ?>
                    <?php if ($isAdmin || current_user_can_module('empresa_maquirenta.pmi_individual')): ?><a class="nav-link sub-link <?= $formatoPmiOpen ? 'active' : '' ?>" href="<?= APP_URL ?>/modulos/empresa_maquirenta/pmi_individual.php"><i class="fa-solid fa-file-shield"></i><span>PMI Individual</span></a><?php endif; ?>
                    <a class="nav-link sub-link <?= $fotocheksOpen ? 'active' : '' ?>" href="<?= APP_URL ?>/modulos/empresa_maquirenta/fotocheks.php"><i class="fa-solid fa-id-card"></i><span>Fotocheks</span></a>
                </div>
            </div>

            <button class="nav-link nav-parent <?= $redaccionOpen ? 'active' : 'collapsed' ?>" type="button" data-bs-toggle="collapse" data-bs-target="#redaccionMenu" aria-expanded="<?= $redaccionOpen ? 'true' : 'false' ?>" aria-controls="redaccionMenu">
                <i class="fa-solid fa-pen-nib"></i><span>Redacción</span><i class="fa-solid fa-chevron-down nav-caret"></i>
            </button>
            <div class="collapse <?= $redaccionOpen ? 'show' : '' ?>" id="redaccionMenu"><div class="submenu">
                <a class="nav-link sub-link <?= $redaccionIngresoOpen ? 'active' : '' ?>" href="<?= APP_URL ?>/modulos/redaccion/correo_ingreso.php"><i class="fa-solid fa-envelope"></i><span>Correo de ingreso</span></a>
                <a class="nav-link sub-link <?= $redaccionRetiroOpen ? 'active' : '' ?>" href="<?= APP_URL ?>/modulos/redaccion/correo_retiro.php"><i class="fa-solid fa-envelope"></i><span>Correo de retiro</span></a>
                <a class="nav-link sub-link <?= $redaccionPernocteOpen ? 'active' : '' ?>" href="<?= APP_URL ?>/modulos/redaccion/correo_pernocte.php"><i class="fa-solid fa-envelope"></i><span>Correo de pernocte</span></a>
                <a class="nav-link sub-link <?= $redaccionWhatsappOpen ? 'active' : '' ?>" href="<?= APP_URL ?>/modulos/redaccion/whatsapp.php"><i class="fa-brands fa-whatsapp"></i><span>WhatsApp</span></a>
            </div></div>
            <a class="nav-link <?= $usuarioOpen ? 'active' : '' ?>" href="<?= APP_URL ?>/modulos/usuario/usuarios.php"><i class="fa-solid fa-users-gear"></i><span>Usuarios</span></a>
            <button class="nav-link nav-parent <?= $configuracionOpen ? 'active' : 'collapsed' ?>" type="button" data-bs-toggle="collapse" data-bs-target="#configuracionMenu" aria-expanded="<?= $configuracionOpen ? 'true' : 'false' ?>" aria-controls="configuracionMenu">
                <i class="fa-solid fa-gear"></i><span>Configuración</span><i class="fa-solid fa-chevron-down nav-caret"></i>
            </button>
            <div class="collapse <?= $configuracionOpen ? 'show' : '' ?>" id="configuracionMenu">
                <div class="submenu">
                    <a class="nav-link sub-link" href="<?= APP_URL ?>/modulos/configuracion/alertas_estado.php"><i class="fa-solid fa-triangle-exclamation"></i><span>Alertas del estado</span></a>
                </div>
            </div>
        <?php endif; ?>

        <?php if (is_gestor_role()): ?>
            <?php if (current_user_can_module('dashboard')): ?>
                <a class="nav-link <?= $dashboardActive ? 'active' : '' ?>" href="<?= APP_URL ?>/panel.php"><i class="fa-solid fa-house"></i><span>Dashboard</span></a>
            <?php endif; ?>
            <?php if (current_user_can_module('control_personal')): ?>
                <button class="nav-link nav-parent <?= $controlPersonalOpen ? 'active' : 'collapsed' ?>" type="button" data-bs-toggle="collapse" data-bs-target="#controlPersonalMenuGestor" aria-expanded="<?= $controlPersonalOpen ? 'true' : 'false' ?>" aria-controls="controlPersonalMenuGestor"><i class="fa-solid fa-people-group"></i><span>Control de personal</span><i class="fa-solid fa-chevron-down nav-caret"></i></button>
                <div class="collapse <?= $controlPersonalOpen ? 'show' : '' ?>" id="controlPersonalMenuGestor"><div class="submenu">
                    <?php if (current_user_can_module('control_personal.dashboard')): ?><a class="nav-link sub-link" href="<?= APP_URL ?>/modulos/control_personal/dashboard_asistencia.php"><i class="fa-solid fa-chart-line"></i><span>Dashboard de asistencia</span></a><?php endif; ?>
                    <?php if (current_user_can_module('control_personal.calendario_laboral')): ?><a class="nav-link sub-link" href="<?= APP_URL ?>/modulos/control_personal/calendario_laboral.php"><i class="fa-solid fa-calendar-days"></i><span>Calendario laboral</span></a><?php endif; ?>
                    <?php if (current_user_can_module('control_personal.horarios')): ?><a class="nav-link sub-link" href="<?= APP_URL ?>/modulos/control_personal/horarios.php"><i class="fa-solid fa-clock"></i><span>Plantillas de horarios</span></a><?php endif; ?>
                    <?php if (current_user_can_module('control_personal.puntos_marcacion')): ?><a class="nav-link sub-link" href="<?= APP_URL ?>/modulos/control_personal/puntos_marcacion.php"><i class="fa-solid fa-location-dot"></i><span>Lugares de marcación</span></a><?php endif; ?>
                    <?php if (current_user_can_module('control_personal.asignaciones')): ?><a class="nav-link sub-link" href="<?= APP_URL ?>/modulos/control_personal/asignaciones.php"><i class="fa-solid fa-user-check"></i><span>Asignaciones</span></a><?php endif; ?>
                    <?php if (current_user_can_module('control_personal.proyectos')): ?><a class="nav-link sub-link" href="<?= APP_URL ?>/modulos/control_personal/proyectos.php"><i class="fa-solid fa-users"></i><span>Clientes</span></a><?php endif; ?>
                    <?php if (current_user_can_module('control_personal.programacion')): ?><a class="nav-link sub-link" href="<?= APP_URL ?>/modulos/control_personal/programacion_personal.php"><i class="fa-solid fa-calendar-plus"></i><span>Calendario y programación de jornadas</span></a><?php endif; ?>
                    <?php if (current_user_can_module('control_personal.control_asistencia')): ?><a class="nav-link sub-link" href="<?= APP_URL ?>/modulos/control_personal/control_asistencia.php"><i class="fa-solid fa-camera"></i><span>Control de asistencia</span></a><?php endif; ?>
                    <?php if (current_user_can_module('control_personal.reportes')): ?><a class="nav-link sub-link" href="<?= APP_URL ?>/modulos/control_personal/reportes.php"><i class="fa-solid fa-file-export"></i><span>Reporte de marcaciones</span></a><?php endif; ?>
                    <?php if (current_user_can_module('control_personal.reporte_asistencias')): ?><a class="nav-link sub-link" href="<?= APP_URL ?>/modulos/control_personal/reporte_asistencias.php"><i class="fa-solid fa-clipboard-check"></i><span>Reporte de asistencias</span></a><?php endif; ?>
                </div></div>
            <?php endif; ?>
            <?php if (current_user_can_module('requisitos') || current_user_can_module('control_personal.personal')): ?>
                <button class="nav-link nav-parent <?= $requisitosOpen ? 'active' : 'collapsed' ?>" type="button" data-bs-toggle="collapse" data-bs-target="#requisitosMenuGestor" aria-expanded="<?= $requisitosOpen ? 'true' : 'false' ?>" aria-controls="requisitosMenuGestor"><i class="fa-solid fa-folder-open"></i><span>Requisitos</span><i class="fa-solid fa-chevron-down nav-caret"></i></button>
                <div class="collapse <?= $requisitosOpen ? 'show' : '' ?>" id="requisitosMenuGestor"><div class="submenu">
                    <?php if (current_user_can_module('control_personal.personal')): ?><a class="nav-link sub-link" href="<?= APP_URL ?>/modulos/aliados/personal.php"><i class="fa-solid fa-users"></i><span>Datos generales</span></a><?php endif; ?>
                    <?php if (current_user_can_module('requisitos.pmi_individual')): ?><a class="nav-link sub-link" href="<?= APP_URL ?>/modulos/requisitos/pmi_individual.php"><i class="fa-solid fa-file-shield"></i><span>PMI Personal</span></a><?php endif; ?>
                    <?php if (current_user_can_module('requisitos.pmi_masivo')): ?><a class="nav-link sub-link" href="<?= APP_URL ?>/modulos/requisitos/pmi_masivo.php"><i class="fa-solid fa-file-import"></i><span>Requisito PMI Masivo</span></a><?php endif; ?>
                </div></div>
            <?php endif; ?>
            <?php if (current_user_can_module('maquinaria')): ?>
                <button class="nav-link nav-parent <?= $maquinariaOpen ? 'active' : 'collapsed' ?>" type="button" data-bs-toggle="collapse" data-bs-target="#maquinariaMenuGestor" aria-expanded="<?= $maquinariaOpen ? 'true' : 'false' ?>" aria-controls="maquinariaMenuGestor"><i class="fa-solid fa-truck-pickup"></i><span>Maquinaria</span><i class="fa-solid fa-chevron-down nav-caret"></i></button>
                <div class="collapse <?= $maquinariaOpen ? 'show' : '' ?>" id="maquinariaMenuGestor"><div class="submenu">
                    <?php if (current_user_can_module('maquinaria.dashboard') || current_user_can_module('maquinaria.documentos')): ?><a class="nav-link sub-link" href="<?= APP_URL ?>/modulos/maquinaria/dashboard.php"><i class="fa-solid fa-chart-pie"></i><span>Dashboard</span></a><?php endif; ?>
                    <?php if (current_user_can_module('maquinaria.datos_generales')): ?><a class="nav-link sub-link" href="<?= APP_URL ?>/modulos/maquinaria/datos_generales.php"><i class="fa-solid fa-clipboard-list"></i><span>Datos generales</span></a><?php endif; ?>
                    <?php if (current_user_can_module('maquinaria.documentos')): ?><a class="nav-link sub-link" href="<?= APP_URL ?>/modulos/maquinaria/documentos.php"><i class="fa-solid fa-file-lines"></i><span>PMI Maquinarias</span></a><?php endif; ?>
                </div></div>
            <?php endif; ?>
            <?php if (current_user_can_module('empresa')): ?>
                <button class="nav-link nav-parent <?= $empresaOpen ? 'active' : 'collapsed' ?>" type="button" data-bs-toggle="collapse" data-bs-target="#empresaMenuGestor" aria-expanded="<?= $empresaOpen ? 'true' : 'false' ?>" aria-controls="empresaMenuGestor"><i class="fa-solid fa-building"></i><span>Empresa</span><i class="fa-solid fa-chevron-down nav-caret"></i></button>
                <div class="collapse <?= $empresaOpen ? 'show' : '' ?>" id="empresaMenuGestor"><div class="submenu">
                    <?php if (current_user_can_module('empresa.datos_generales')): ?><a class="nav-link sub-link" href="<?= APP_URL ?>/modulos/empresa/datos_generales.php"><i class="fa-solid fa-address-card"></i><span>Datos generales</span></a><?php endif; ?>
                    <?php if (current_user_can_module('empresa.documentos')): ?><a class="nav-link sub-link" href="<?= APP_URL ?>/modulos/empresa/documentos.php"><i class="fa-solid fa-file-lines"></i><span>Documentos</span></a><?php endif; ?>
                    <?php if (current_user_can_module('empresa.seguridad')): ?><a class="nav-link sub-link" href="<?= APP_URL ?>/modulos/empresa/seguridad.php"><i class="fa-solid fa-shield-halved"></i><span>Seguridad</span></a><?php endif; ?>
                    <?php if (current_user_can_module('empresa.calidad')): ?><a class="nav-link sub-link" href="<?= APP_URL ?>/modulos/empresa/calidad.php"><i class="fa-solid fa-award"></i><span>Calidad</span></a><?php endif; ?>
                    <?php if (current_user_can_module('empresa.medio_ambiente')): ?><a class="nav-link sub-link" href="<?= APP_URL ?>/modulos/empresa/medio_ambiente.php"><i class="fa-solid fa-leaf"></i><span>Medio ambiente</span></a><?php endif; ?>
                </div></div>
            <?php endif; ?>
            <?php if (current_user_can_module('clientes')): ?>
                <button class="nav-link nav-parent <?= $clientesOpen ? 'active' : 'collapsed' ?>" type="button" data-bs-toggle="collapse" data-bs-target="#clientesMenuGestor" aria-expanded="<?= $clientesOpen ? 'true' : 'false' ?>" aria-controls="clientesMenuGestor"><i class="fa-solid fa-address-book"></i><span>Clientes</span><i class="fa-solid fa-chevron-down nav-caret"></i></button>
                <div class="collapse <?= $clientesOpen ? 'show' : '' ?>" id="clientesMenuGestor"><div class="submenu">
                    <?php if (current_user_can_module('clientes.informacion')): ?><a class="nav-link sub-link <?= $clientesInformacionOpen ? 'active' : '' ?>" href="<?= APP_URL ?>/modulos/clientes/informacion.php"><i class="fa-solid fa-address-card"></i><span>Información de clientes</span></a><?php endif; ?>
                    <?php if (current_user_can_module('clientes.pmi')): ?><a class="nav-link sub-link <?= $clientesPmiOpen ? 'active' : '' ?>" href="<?= APP_URL ?>/modulos/clientes/pmi.php"><i class="fa-solid fa-file-shield"></i><span>PMI Clientes</span></a><?php endif; ?>
                    <?php if (current_user_can_module('clientes.informacion_proyectos')): ?><a class="nav-link sub-link <?= $clientesProyectosOpen ? 'active' : '' ?>" href="<?= APP_URL ?>/modulos/clientes/informacion_proyectos.php"><i class="fa-solid fa-folder-open"></i><span>Información de proyectos</span></a><?php endif; ?>
                </div></div>
            <?php endif; ?>
            <?php if (current_user_can_module('compras') && current_user_can_module('compras.registro')): ?>
                <button class="nav-link nav-parent <?= $comprasOpen ? 'active' : 'collapsed' ?>" type="button" data-bs-toggle="collapse" data-bs-target="#comprasMenuGestor" aria-expanded="<?= $comprasOpen ? 'true' : 'false' ?>" aria-controls="comprasMenuGestor"><i class="fa-solid fa-cart-shopping"></i><span>Compras</span><i class="fa-solid fa-chevron-down nav-caret"></i></button>
                <div class="collapse <?= $comprasOpen ? 'show' : '' ?>" id="comprasMenuGestor"><div class="submenu">
                    <a class="nav-link sub-link <?= $comprasRegistroOpen ? 'active' : '' ?>" href="<?= APP_URL ?>/modulos/compras/registro.php"><i class="fa-solid fa-file-invoice"></i><span>Registro de compras</span></a>
                </div></div>
            <?php endif; ?>
            <?php if (current_user_can_module('cobranzas') && current_user_can_module('cobranzas.valorizacion')): ?>
                <button class="nav-link nav-parent <?= $cobranzasOpen ? 'active' : 'collapsed' ?>" type="button" data-bs-toggle="collapse" data-bs-target="#cobranzasMenuGestor" aria-expanded="<?= $cobranzasOpen ? 'true' : 'false' ?>" aria-controls="cobranzasMenuGestor"><i class="fa-solid fa-money-bill-transfer"></i><span>Cobranzas</span><i class="fa-solid fa-chevron-down nav-caret"></i></button>
                <div class="collapse <?= $cobranzasOpen ? 'show' : '' ?>" id="cobranzasMenuGestor"><div class="submenu">
                    <?php if (current_user_can_module('cobranzas.valorizacion')): ?><a class="nav-link sub-link <?= $cobranzasValorizacionOpen ? 'active' : '' ?>" href="<?= APP_URL ?>/modulos/cobranzas/valorizacion.php"><i class="fa-solid fa-file-invoice-dollar"></i><span>Valorización</span></a><?php endif; ?>
                </div></div>
            <?php endif; ?>
            <?php if (current_user_can_module('finanzas') && (current_user_can_module('finanzas.gastos_personal') || current_user_can_module('finanzas.depositos_personal') || current_user_can_module('finanzas.pagos_pendientes'))): ?>
                <button class="nav-link nav-parent <?= $finanzasOpen ? 'active' : 'collapsed' ?>" type="button" data-bs-toggle="collapse" data-bs-target="#finanzasMenuGestor" aria-expanded="<?= $finanzasOpen ? 'true' : 'false' ?>" aria-controls="finanzasMenuGestor"><i class="fa-solid fa-coins"></i><span>Finanzas</span><i class="fa-solid fa-chevron-down nav-caret"></i></button>
                <div class="collapse <?= $finanzasOpen ? 'show' : '' ?>" id="finanzasMenuGestor"><div class="submenu">
                    <?php if (current_user_can_module('finanzas.gastos_personal')): ?><a class="nav-link sub-link <?= $finanzasGastosOpen ? 'active' : '' ?>" href="<?= APP_URL ?>/modulos/finanzas/gastos_personal.php"><i class="fa-solid fa-receipt"></i><span>Gastos de personal</span></a><?php endif; ?>
                    <?php if (current_user_can_module('finanzas.depositos_personal')): ?><a class="nav-link sub-link <?= $finanzasDepositosOpen ? 'active' : '' ?>" href="<?= APP_URL ?>/modulos/finanzas/depositos_personal.php"><i class="fa-solid fa-money-bill-transfer"></i><span>Depósitos al personal</span></a><?php endif; ?>
                    <?php if (current_user_can_module('finanzas.pagos_pendientes')): ?><a class="nav-link sub-link <?= $finanzasPagosPendientesOpen ? 'active' : '' ?>" href="<?= APP_URL ?>/modulos/finanzas/pagos_pendientes.php"><i class="fa-solid fa-clock"></i><span>Pagos pendientes</span></a><?php endif; ?>
                </div></div>
            <?php endif; ?>
            <?php if (current_user_can_module('empresa_maquirenta')): ?>
                <button class="nav-link nav-parent <?= $empresaMaquirentaOpen ? 'active' : 'collapsed' ?>" type="button" data-bs-toggle="collapse" data-bs-target="#empresaMaquirentaMenuGestor" aria-expanded="<?= $empresaMaquirentaOpen ? 'true' : 'false' ?>" aria-controls="empresaMaquirentaMenuGestor"><i class="fa-solid fa-building-circle-check"></i><span>Empresa Maquirenta</span><i class="fa-solid fa-chevron-down nav-caret"></i></button>
                <div class="collapse <?= $empresaMaquirentaOpen ? 'show' : '' ?>" id="empresaMaquirentaMenuGestor"><div class="submenu">
                    <?php if (current_user_can_module('empresa_maquirenta.dashboard')): ?><a class="nav-link sub-link <?= $empresaMaquirentaDashboardOpen ? 'active' : '' ?>" href="<?= APP_URL ?>/modulos/empresa_maquirenta/dashboard.php"><i class="fa-solid fa-chart-pie"></i><span>Dashboard</span></a><?php endif; ?>
                    <?php if (current_user_can_module('empresa_maquirenta.datos_generales')): ?><a class="nav-link sub-link" href="<?= APP_URL ?>/modulos/empresa_maquirenta/datos_generales.php"><i class="fa-solid fa-address-card"></i><span>Datos generales</span></a><?php endif; ?>
                    <?php if (current_user_can_module('empresa_maquirenta.valorizaciones')): ?><a class="nav-link sub-link <?= $valorizacionesOpen ? 'active' : '' ?>" href="<?= APP_URL ?>/modulos/empresa_maquirenta/valorizaciones.php"><i class="fa-solid fa-file-invoice-dollar"></i><span>Valorizaciones</span></a><?php endif; ?>
                    <?php if (current_user_can_module('empresa_maquirenta.documentos') || current_user_can_module('empresa_maquirenta.informes') || current_user_can_module('empresa_maquirenta.charla_preoperacional') || current_user_can_module('empresa_maquirenta.pms') || current_user_can_module('empresa_maquirenta.permiso_trabajo') || current_user_can_module('empresa_maquirenta.parada_planta') || current_user_can_module('empresa_maquirenta.audios_charla') || current_user_can_module('empresa_maquirenta.participacion_pms')): ?>
                    <button class="nav-link sub-link nav-parent <?= $ventanillaOpen ? 'active' : 'collapsed' ?>" type="button" data-bs-toggle="collapse" data-bs-target="#ventanillaMenuGestor" aria-expanded="<?= $ventanillaOpen ? 'true' : 'false' ?>" aria-controls="ventanillaMenuGestor"><i class="fa-solid fa-file-lines"></i><span>Central Térmica Ventanilla</span><i class="fa-solid fa-chevron-down nav-caret"></i></button>
                    <div class="collapse <?= $ventanillaOpen ? 'show' : '' ?>" id="ventanillaMenuGestor"><div class="submenu ms-3"><a class="nav-link sub-link" href="<?= APP_URL ?>/modulos/empresa_maquirenta/informes.php"><i class="fa-solid fa-chart-column"></i><span>Informes</span></a><a class="nav-link sub-link" href="<?= APP_URL ?>/modulos/empresa_maquirenta/charla_preoperacional.php"><i class="fa-solid fa-person-chalkboard"></i><span>Charla preoperacional</span></a><?php if (current_user_can_module('empresa_maquirenta.pms')): ?><a class="nav-link sub-link <?= $pmsOpen ? 'active' : '' ?>" href="<?= APP_URL ?>/modulos/empresa_maquirenta/pms.php"><i class="fa-solid fa-file-invoice"></i><span>PMS</span></a><?php endif; ?><?php if (current_user_can_module('empresa_maquirenta.permiso_trabajo')): ?><a class="nav-link sub-link <?= $permisoTrabajoOpen ? 'active' : '' ?>" href="<?= APP_URL ?>/modulos/empresa_maquirenta/permiso_trabajo.php"><i class="fa-solid fa-file-signature"></i><span>Permiso de trabajo</span></a><?php endif; ?><?php if (current_user_can_module('empresa_maquirenta.parada_planta')): ?><a class="nav-link sub-link <?= $paradaPlantaOpen ? 'active' : '' ?>" href="<?= APP_URL ?>/modulos/empresa_maquirenta/parada_planta.php"><i class="fa-solid fa-industry"></i><span>Parada de Planta</span></a><?php endif; ?><?php if (current_user_can_module('empresa_maquirenta.audios_charla')): ?><a class="nav-link sub-link <?= $audiosCharlaOpen ? 'active' : '' ?>" href="<?= APP_URL ?>/modulos/empresa_maquirenta/audios_charla.php"><i class="fa-solid fa-headphones"></i><span>Audios de Charla</span></a><?php endif; ?><?php if (current_user_can_module('empresa_maquirenta.participacion_pms')): ?><a class="nav-link sub-link <?= $participacionPmsOpen ? 'active' : '' ?>" href="<?= APP_URL ?>/modulos/empresa_maquirenta/participacion_pms.php"><i class="fa-solid fa-file-circle-check"></i><span>Participación de PMS</span></a><?php endif; ?></div></div>
                    <?php endif; ?>
                    <?php if (current_user_can_module('empresa_maquirenta.seguridad') || current_user_can_module('empresa_maquirenta.informes_santa_rosa') || current_user_can_module('empresa_maquirenta.charla_preoperacional_santa_rosa') || current_user_can_module('empresa_maquirenta.pms_santa_rosa') || current_user_can_module('empresa_maquirenta.permiso_trabajo_santa_rosa') || current_user_can_module('empresa_maquirenta.parada_planta_santa_rosa') || current_user_can_module('empresa_maquirenta.audios_charla_santa_rosa') || current_user_can_module('empresa_maquirenta.participacion_pms_santa_rosa')): ?>
                    <button class="nav-link sub-link nav-parent <?= $santaRosaOpen ? 'active' : 'collapsed' ?>" type="button" data-bs-toggle="collapse" data-bs-target="#santaRosaMenuGestor" aria-expanded="<?= $santaRosaOpen ? 'true' : 'false' ?>" aria-controls="santaRosaMenuGestor"><i class="fa-solid fa-shield-halved"></i><span>Central Térmica Santa Rosa</span><i class="fa-solid fa-chevron-down nav-caret"></i></button>
                    <div class="collapse <?= $santaRosaOpen ? 'show' : '' ?>" id="santaRosaMenuGestor"><div class="submenu ms-3"><a class="nav-link sub-link" href="<?= APP_URL ?>/modulos/empresa_maquirenta/informes_santa_rosa.php"><i class="fa-solid fa-chart-column"></i><span>Informes</span></a><a class="nav-link sub-link" href="<?= APP_URL ?>/modulos/empresa_maquirenta/charla_preoperacional_santa_rosa.php"><i class="fa-solid fa-person-chalkboard"></i><span>Charla preoperacional</span></a><?php if (current_user_can_module('empresa_maquirenta.pms_santa_rosa')): ?><a class="nav-link sub-link <?= $pmsSantaRosaOpen ? 'active' : '' ?>" href="<?= APP_URL ?>/modulos/empresa_maquirenta/pms_santa_rosa.php"><i class="fa-solid fa-file-invoice"></i><span>PMS</span></a><?php endif; ?><?php if (current_user_can_module('empresa_maquirenta.permiso_trabajo_santa_rosa')): ?><a class="nav-link sub-link <?= $permisoTrabajoSantaRosaOpen ? 'active' : '' ?>" href="<?= APP_URL ?>/modulos/empresa_maquirenta/permiso_trabajo_santa_rosa.php"><i class="fa-solid fa-file-signature"></i><span>Permiso de trabajo</span></a><?php endif; ?><?php if (current_user_can_module('empresa_maquirenta.parada_planta_santa_rosa')): ?><a class="nav-link sub-link <?= $paradaPlantaSantaRosaOpen ? 'active' : '' ?>" href="<?= APP_URL ?>/modulos/empresa_maquirenta/parada_planta_santa_rosa.php"><i class="fa-solid fa-industry"></i><span>Parada de Planta</span></a><?php endif; ?><?php if (current_user_can_module('empresa_maquirenta.audios_charla_santa_rosa')): ?><a class="nav-link sub-link <?= $audiosCharlaSantaRosaOpen ? 'active' : '' ?>" href="<?= APP_URL ?>/modulos/empresa_maquirenta/audios_charla_santa_rosa.php"><i class="fa-solid fa-headphones"></i><span>Audios de Charla</span></a><?php endif; ?><?php if (current_user_can_module('empresa_maquirenta.participacion_pms_santa_rosa')): ?><a class="nav-link sub-link <?= $participacionPmsSantaRosaOpen ? 'active' : '' ?>" href="<?= APP_URL ?>/modulos/empresa_maquirenta/participacion_pms_santa_rosa.php"><i class="fa-solid fa-file-circle-check"></i><span>Participación de PMS</span></a><?php endif; ?></div></div>
                    <?php endif; ?>
                    <?php if (current_user_can_module('empresa_maquirenta.formatos')): ?>
                    <a class="nav-link sub-link <?= $formatosOpen ? 'active' : '' ?>" href="<?= APP_URL ?>/modulos/empresa_maquirenta/formatos.php"><i class="fa-solid fa-file-invoice"></i><span>Formatos</span></a>
                    <?php endif; ?>
                    <?php if (current_user_can_module('empresa_maquirenta.personal')): ?><a class="nav-link sub-link <?= $formatoPersonalOpen ? 'active' : '' ?>" href="<?= APP_URL ?>/modulos/empresa_maquirenta/personal.php"><i class="fa-solid fa-users"></i><span>Personal</span></a><?php endif; ?>
                    <?php if (current_user_can_module('empresa_maquirenta.pmi_individual')): ?><a class="nav-link sub-link <?= $formatoPmiOpen ? 'active' : '' ?>" href="<?= APP_URL ?>/modulos/empresa_maquirenta/pmi_individual.php"><i class="fa-solid fa-file-shield"></i><span>PMI Individual</span></a><?php endif; ?>
                    <?php if (current_user_can_module('empresa_maquirenta.fotocheks')): ?><a class="nav-link sub-link <?= $fotocheksOpen ? 'active' : '' ?>" href="<?= APP_URL ?>/modulos/empresa_maquirenta/fotocheks.php"><i class="fa-solid fa-id-card"></i><span>Fotocheks</span></a><?php endif; ?>
                </div></div>
            <?php endif; ?>
            <?php if (current_user_can_module('redaccion')): ?>
                <button class="nav-link nav-parent <?= $redaccionOpen ? 'active' : 'collapsed' ?>" type="button" data-bs-toggle="collapse" data-bs-target="#redaccionMenuGestor" aria-expanded="<?= $redaccionOpen ? 'true' : 'false' ?>" aria-controls="redaccionMenuGestor">
                    <i class="fa-solid fa-pen-nib"></i><span>Redacción</span><i class="fa-solid fa-chevron-down nav-caret"></i>
                </button>
                <div class="collapse <?= $redaccionOpen ? 'show' : '' ?>" id="redaccionMenuGestor"><div class="submenu">
                    <?php if (current_user_can_module('redaccion.correo_ingreso')): ?><a class="nav-link sub-link <?= $redaccionIngresoOpen ? 'active' : '' ?>" href="<?= APP_URL ?>/modulos/redaccion/correo_ingreso.php"><i class="fa-solid fa-envelope"></i><span>Correo de ingreso</span></a><?php endif; ?>
                    <?php if (current_user_can_module('redaccion.correo_retiro')): ?><a class="nav-link sub-link <?= $redaccionRetiroOpen ? 'active' : '' ?>" href="<?= APP_URL ?>/modulos/redaccion/correo_retiro.php"><i class="fa-solid fa-envelope"></i><span>Correo de retiro</span></a><?php endif; ?>
                    <?php if (current_user_can_module('redaccion.correo_pernocte')): ?><a class="nav-link sub-link <?= $redaccionPernocteOpen ? 'active' : '' ?>" href="<?= APP_URL ?>/modulos/redaccion/correo_pernocte.php"><i class="fa-solid fa-envelope"></i><span>Correo de pernocte</span></a><?php endif; ?>
                    <?php if (current_user_can_module('redaccion.whatsapp')): ?><a class="nav-link sub-link <?= $redaccionWhatsappOpen ? 'active' : '' ?>" href="<?= APP_URL ?>/modulos/redaccion/whatsapp.php"><i class="fa-brands fa-whatsapp"></i><span>WhatsApp</span></a><?php endif; ?>
                </div></div>
            <?php endif; ?>
            <?php if (current_user_can_module('usuarios')): ?>
                <a class="nav-link <?= $usuarioOpen ? 'active' : '' ?>" href="<?= APP_URL ?>/modulos/usuario/usuarios.php"><i class="fa-solid fa-users-gear"></i><span>Usuarios</span></a>
            <?php endif; ?>
            <?php if (current_user_can_module('configuracion')): ?>
                <button class="nav-link nav-parent <?= $configuracionOpen ? 'active' : 'collapsed' ?>" type="button" data-bs-toggle="collapse" data-bs-target="#configuracionMenuGestor" aria-expanded="<?= $configuracionOpen ? 'true' : 'false' ?>" aria-controls="configuracionMenuGestor"><i class="fa-solid fa-gear"></i><span>Configuración</span><i class="fa-solid fa-chevron-down nav-caret"></i></button>
                <div class="collapse <?= $configuracionOpen ? 'show' : '' ?>" id="configuracionMenuGestor"><div class="submenu">
                    <?php if (current_user_can_module('configuracion.alertas_estado')): ?><a class="nav-link sub-link" href="<?= APP_URL ?>/modulos/configuracion/alertas_estado.php"><i class="fa-solid fa-triangle-exclamation"></i><span>Alertas del estado</span></a><?php endif; ?>
                </div></div>
            <?php endif; ?>
        <?php endif; ?>

        <a class="nav-link sidebar-logout" href="<?= APP_URL ?>/salir.php"><i class="fa-solid fa-right-from-bracket"></i><span>Cerrar sesión</span></a>
    </nav>
    <div class="sidebar-footer">
        <strong>© <?= date('Y') ?> Life Maquinarias</strong>
        <span>Todos los derechos reservados.</span>
    </div>
</aside>
