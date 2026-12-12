<?php
require_once __DIR__ . '/../../includes/security.php';
require_once __DIR__ . '/../../config/database.php';
require_module_access('clientes.informacion_proyectos');

$search = trim(is_string($_GET['q'] ?? null) ? $_GET['q'] : '');
$search = mb_substr($search, 0, 100, 'UTF-8');
$page = max(1, (int) ($_GET['pagina'] ?? 1));
$perPage = 25;
$where = ' WHERE EXISTS (SELECT 1 FROM client_project_assignments a WHERE a.project_id=p.id)';
$params = [];
if ($search !== '') {
    $term = '%' . strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
    $where .= " AND (p.name LIKE :project ESCAPE '!' OR ap.ruc LIKE :ruc ESCAPE '!'
        OR EXISTS (SELECT 1 FROM client_project_assignments a JOIN clients c ON c.id=a.client_id
                   WHERE a.project_id=p.id AND c.business_name LIKE :client ESCAPE '!'))";
    $params = [':project' => $term, ':ruc' => $term, ':client' => $term];
}
$from = ' FROM client_project_catalog p LEFT JOIN attendance_projects ap ON ap.name=p.name';
$count = db()->prepare('SELECT COUNT(*)' . $from . $where);
$count->execute($params);
$total = (int) $count->fetchColumn();
$pages = max(1, (int) ceil($total / $perPage));
$page = min($page, $pages);
$query = db()->prepare('SELECT p.id,p.name,ap.id AS attendance_project_id,ap.ruc' . $from . $where . ' ORDER BY p.name,p.id LIMIT :limit OFFSET :offset');
foreach ($params as $key => $value) $query->bindValue($key, $value, PDO::PARAM_STR);
$query->bindValue(':limit', $perPage, PDO::PARAM_INT);
$query->bindValue(':offset', ($page - 1) * $perPage, PDO::PARAM_INT);
$query->execute();
$projects = $query->fetchAll();
$canManageProjects = current_user_can_module('control_personal.proyectos');
$canManageCatalog = current_user_can_module('clientes.informacion');
require __DIR__ . '/../../includes/header.php';
?>
<div class="page-title"><div><h1>Información de proyectos</h1><p>Proyectos asociados a clientes.</p></div></div>
<div class="work-panel">
    <form class="d-flex justify-content-end align-items-center gap-2 flex-wrap mb-3" method="get" role="search">
        <label class="visually-hidden" for="projectClientSearch">Buscar proyecto, cliente o RUC</label>
        <input class="form-control form-control-sm" style="width:min(320px,100%)" id="projectClientSearch" name="q" type="search" maxlength="100" value="<?= e($search) ?>" placeholder="Proyecto, cliente o RUC">
        <button class="btn btn-success btn-sm" type="submit">Buscar</button>
    </form>
    <div class="table-responsive"><table class="table table-hover align-middle mb-0">
        <thead><tr><th>Razón social</th><th>RUC</th><th>Acciones</th></tr></thead><tbody>
        <?php foreach ($projects as $project): ?>
            <tr><td><?= e($project['name']) ?></td><td><?= e(trim((string) ($project['ruc'] ?? '')) ?: '-') ?></td>
                <td class="text-nowrap"><?php if ($canManageProjects && !empty($project['attendance_project_id'])): ?><button type="button" class="btn btn-sm btn-outline-primary js-info-project-edit" data-id="<?= (int) $project['attendance_project_id'] ?>" data-name="<?= e($project['name']) ?>" data-ruc="<?= e($project['ruc'] ?? '') ?>" title="Editar proyecto" aria-label="Editar <?= e($project['name']) ?>"><i class="fa-solid fa-pen-to-square"></i></button><?php endif; ?>
                    <?php if ($canManageCatalog && ($canManageProjects || empty($project['attendance_project_id']))): ?><button type="button" class="btn btn-sm btn-outline-danger js-info-project-delete" data-id="<?= (int) $project['id'] ?>" data-name="<?= e($project['name']) ?>" title="Eliminar proyecto" aria-label="Eliminar <?= e($project['name']) ?>"><i class="fa-solid fa-trash"></i></button><?php endif; ?>
                    <?php if (!$canManageCatalog && !$canManageProjects): ?>—<?php endif; ?></td></tr>
        <?php endforeach; ?>
        <?php if (!$projects): ?><tr><td colspan="3" class="text-center text-muted py-4"><?= $search !== '' ? 'No se encontraron proyectos para esta búsqueda.' : 'No hay proyectos asociados a clientes.' ?></td></tr><?php endif; ?>
        </tbody></table></div>
    <?php if ($pages > 1): ?><nav class="d-flex justify-content-end align-items-center gap-2 mt-3" aria-label="Páginas de proyectos"><span class="small text-muted">Página <?= $page ?> de <?= $pages ?> · <?= $total ?> proyectos</span><?php if ($page > 1): ?><a class="btn btn-sm btn-outline-secondary" href="?<?= e(http_build_query(['q'=>$search,'pagina'=>$page-1])) ?>">Anterior</a><?php endif; ?><?php if ($page < $pages): ?><a class="btn btn-sm btn-outline-secondary" href="?<?= e(http_build_query(['q'=>$search,'pagina'=>$page+1])) ?>">Siguiente</a><?php endif; ?></nav><?php endif; ?>
</div>
<?php if ($canManageProjects): ?>
<div class="modal fade" id="infoProjectEditModal" tabindex="-1" aria-labelledby="infoProjectEditTitle" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><form class="modal-content" id="infoProjectEditForm">
    <div class="modal-header"><h2 class="modal-title fs-5" id="infoProjectEditTitle">Editar proyecto</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button></div>
    <div class="modal-body"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="id" id="infoProjectEditId"><label class="form-label" for="infoProjectEditName">Nombre del proyecto</label><input class="form-control" id="infoProjectEditName" name="name" maxlength="180" required><label class="form-label mt-3" for="infoProjectEditRuc">RUC <span class="text-muted">(opcional)</span></label><input class="form-control" id="infoProjectEditRuc" name="ruc"></div>
    <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button><button type="submit" class="btn btn-primary">Guardar</button></div>
</form></div></div>
<?php endif; ?>
<script>
document.addEventListener('DOMContentLoaded', () => {
    const editElement = document.getElementById('infoProjectEditModal');
    const editForm = document.getElementById('infoProjectEditForm');
    document.querySelectorAll('.js-info-project-edit').forEach(button => button.addEventListener('click', () => {
        if (!editElement || !editForm) return;
        document.getElementById('infoProjectEditId').value = button.dataset.id || '';
        document.getElementById('infoProjectEditName').value = button.dataset.name || '';
        document.getElementById('infoProjectEditRuc').value = button.dataset.ruc || '';
        bootstrap.Modal.getOrCreateInstance(editElement).show();
    }));
    editForm?.addEventListener('submit', async event => {
        event.preventDefault();
        if (!editForm.reportValidity()) return;
        const button = editForm.querySelector('[type="submit"]');
        button.disabled = true;
        try {
            const response = await fetch(<?= json_encode(APP_URL . '/servicios/control_personal/guardar_proyecto.php') ?>, {method:'POST', body:new FormData(editForm)});
            const data = await response.json();
            if (!response.ok || !data.ok) throw new Error(data.message || 'No se pudo guardar el proyecto.');
            window.location.reload();
        } catch (error) { Swal.fire('Atención', error.message, 'warning'); button.disabled = false; }
    });
    document.querySelectorAll('.js-info-project-delete').forEach(button => button.addEventListener('click', async () => {
        const result = await Swal.fire({icon:'warning', title:'¿Eliminar proyecto?', text:'El proyecto «' + button.dataset.name + '» se eliminará de Clientes y Control de personal.', showCancelButton:true, confirmButtonText:'Sí, eliminar', cancelButtonText:'Cancelar', confirmButtonColor:'#dc3545'});
        if (!result.isConfirmed) return;
        button.disabled = true;
        const body = new FormData();
        body.append('csrf_token', <?= json_encode(csrf_token()) ?>);
        body.append('action', 'delete');
        body.append('project_id', button.dataset.id);
        try {
            const response = await fetch(<?= json_encode(APP_URL . '/modulos/clientes/proyectos_catalogo.php') ?>, {method:'POST', body});
            const data = await response.json();
            if (!response.ok || !data.ok) throw new Error(data.message || 'No se pudo eliminar el proyecto.');
            window.location.reload();
        } catch (error) { Swal.fire('Atención', error.message, 'warning'); button.disabled = false; }
    }));
});
</script>
<?php require __DIR__ . '/../../includes/footer.php'; ?>
