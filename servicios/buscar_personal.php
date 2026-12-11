<?php
require_once __DIR__ . '/../includes/security.php';
require_once __DIR__ . '/../config/database.php';
require_module_access('requisitos.pmi_individual');

if (is_personal_role()) {
    $stmt = db()->prepare("SELECT w.id, CONCAT(w.full_name, ' - ', w.document_number, ' - ', COALESCE(c.name, 'Sin empresa')) AS text
        FROM workers w LEFT JOIN companies c ON c.id = w.company_id WHERE w.id = :id LIMIT 1");
    $stmt->execute(['id' => current_user_worker_id()]);
    json_response(['results' => $stmt->fetchAll()]);
}
$companyFilter = (string) ($_GET['empresa_id'] ?? '');
$allCompanies = $companyFilter === 'todos';
$companyId = filter_var($companyFilter, FILTER_VALIDATE_INT);
if (!$allCompanies && (!$companyId || $companyId < 1)) {
    json_response(['results' => []]);
}
$term = trim((string) ($_GET['q'] ?? ''));
$q = '%' . $term . '%';
$stmt = db()->prepare("SELECT w.id, CONCAT(w.full_name, ' - ', w.document_number, ' - ', COALESCE(c.name, 'Sin empresa')) AS text
    FROM workers w LEFT JOIN companies c ON c.id = w.company_id
    WHERE " . ($allCompanies ? '' : 'w.company_id = :company_id AND ') . "(w.full_name LIKE :q_name OR w.document_number LIKE :q_document)
    ORDER BY w.full_name, w.id LIMIT 20");
$params = ['q_name' => $q, 'q_document' => $q];
if (!$allCompanies) $params['company_id'] = $companyId;
$stmt->execute($params);
json_response(['results' => $stmt->fetchAll()]);
