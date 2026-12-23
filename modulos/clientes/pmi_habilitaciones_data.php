<?php
$habilitations = [];
$habilitationSearch = trim((string) ($_GET['habilitacion_buscar'] ?? ''));
$habilitationSearch = function_exists('mb_substr') ? mb_substr($habilitationSearch, 0, 100) : substr($habilitationSearch, 0, 100);
$habilitationPage = max(1, (int) ($_GET['habilitacion_pagina'] ?? 1));
$habilitationArea = ($_GET['habilitacion_area'] ?? 'personal') === 'equipo' ? 'equipo' : 'personal';
$habilitationOrder = ($_GET['habilitacion_orden'] ?? 'alfabetico') === 'recientes' ? 'recientes' : 'alfabetico';
$habilitationPageSize = 5;
$habilitationTotal = 0;
$habilitationPages = 1;
$habilitationCards = [];
if ($clientId) {
    $habilitationFrom = " FROM client_pmi_habilitations h
        LEFT JOIN workers w ON h.area = 'personal' AND w.id = h.subject_id
        LEFT JOIN maquinarias m ON h.area = 'equipo' AND m.id = h.subject_id
        LEFT JOIN users u ON u.id = h.registered_by_user_id
        WHERE h.client_id = :client_id AND h.project_id = :project_id AND h.area = :area AND h.is_hidden=0";
    $habilitationParams = ['client_id' => $clientId, 'project_id' => $projectId, 'area' => $habilitationArea];
    $stmt = db()->prepare("SELECT h.*, COALESCE(w.full_name, m.equipo, 'Registro eliminado') AS subject_name,
        COALESCE(w.document_number, m.serie_placa, '') AS subject_detail, COALESCE(u.name, '-') AS registered_by
        " . $habilitationFrom . "
        ORDER BY FIELD(h.area, 'personal', 'equipo'), subject_name, h.id");
    $stmt->execute($habilitationParams);
    $allHabilitations = $stmt->fetchAll();
    $allCards = [];
    foreach ($allHabilitations as $row) {
        $title = trim((string) ($row['group_title'] ?? ''));
        $isGroup = $row['area'] === 'personal' && $row['habilitation_type'] === 'grupal' && $title !== '';
        $key = $isGroup ? 'group:' . mb_strtolower($title) : 'record:' . $row['id'];
        if (!isset($allCards[$key])) $allCards[$key] = ['is_group' => $isGroup, 'title' => $title, 'members' => []];
        $allCards[$key]['members'][] = $row;
    }
    foreach ($allCards as &$card) {
        if (!$card['is_group']) continue;
        usort($card['members'], static function (array $a, array $b) use ($habilitationOrder): int {
            if ($habilitationOrder === 'recientes') return (int) $b['id'] <=> (int) $a['id'];
            return strnatcasecmp(mb_strtolower((string) $a['subject_name'], 'UTF-8'), mb_strtolower((string) $b['subject_name'], 'UTF-8'))
                ?: ((int) $b['id'] <=> (int) $a['id']);
        });
    }
    unset($card);
    if ($habilitationSearch !== '') {
        $needle = mb_strtolower($habilitationSearch);
        $allCards = array_filter($allCards, static function (array $card) use ($needle): bool {
            if (mb_strpos(mb_strtolower($card['title']), $needle) !== false) return true;
            foreach ($card['members'] as $member) {
                if (mb_strpos(mb_strtolower($member['subject_name'] . ' ' . $member['subject_detail']), $needle) !== false) return true;
            }
            return false;
        });
    }
    uasort($allCards, static function (array $a, array $b) use ($habilitationOrder): int {
        $firstId = static fn(array $card): int => min(array_map('intval', array_column($card['members'], 'id')));
        if ($habilitationOrder === 'recientes') return $firstId($b) <=> $firstId($a);
        $name = static fn(array $card): string => mb_strtolower(trim((string) ($card['is_group'] ? $card['title'] : $card['members'][0]['subject_name'])), 'UTF-8');
        return strnatcasecmp($name($a), $name($b)) ?: ($firstId($b) <=> $firstId($a));
    });
    $habilitationTotal = count($allCards);
    $habilitationPages = max(1, (int) ceil($habilitationTotal / $habilitationPageSize));
    $habilitationPage = min($habilitationPage, $habilitationPages);
    $selectedCards = array_slice(array_values($allCards), ($habilitationPage - 1) * $habilitationPageSize, $habilitationPageSize);
    foreach ($selectedCards as $card) foreach ($card['members'] as $member) $habilitations[] = $member;
    $workerPositions = db()->prepare('SELECT p.id, p.name FROM client_pmi_habilitation_positions hp JOIN worker_positions wp ON wp.worker_id = ? AND wp.position_id = hp.position_id JOIN client_pmi_general_positions gp ON gp.client_id = ? AND gp.project_id = ? AND gp.position_id = hp.position_id JOIN positions p ON p.id = hp.position_id WHERE hp.habilitation_id = ? ORDER BY p.name, p.id');
    // Los requisitos se definen por cliente y puesto; el último registro del trabajador aporta sus datos.
    $workerDocs = db()->prepare("SELECT wr.id, pr.position_id, rc.name, rc.id AS catalog_id,
        wr.registration_date, wr.start_date, wr.end_date, wr.file_path, COALESCE(u.name, '-') AS registered_by
        FROM client_pmi_general_position_requirements pr
        JOIN requirements_catalog rc ON rc.id = pr.requirement_id
        LEFT JOIN worker_requirements wr ON wr.id = (
            SELECT latest.id FROM worker_requirements latest
            WHERE latest.worker_id = :subject_id AND latest.position_id = pr.position_id AND latest.requirement_id = pr.requirement_id
            ORDER BY latest.registration_date DESC, latest.id DESC LIMIT 1
        )
        LEFT JOIN users u ON u.id = wr.registered_by_user_id
        WHERE pr.client_id = :client_id AND pr.project_id = :project_id AND pr.position_id = :position_id ORDER BY rc.name");
    $customDocs = db()->prepare("SELECT cr.id, rp.position_id, r.name, r.id AS catalog_id, cr.registration_date, cr.start_date, cr.end_date, cr.file_path, COALESCE(u.name,'-') AS registered_by, 1 AS is_custom
        FROM client_pmi_custom_requirements r JOIN client_pmi_custom_requirement_positions rp ON rp.requirement_id=r.id
        LEFT JOIN client_pmi_custom_requirement_records cr ON cr.requirement_id=r.id AND cr.position_id=rp.position_id AND cr.habilitation_id=:habilitation_id
        LEFT JOIN users u ON u.id=cr.registered_by_user_id
        WHERE r.client_id=:client_id AND r.project_id=:project_id AND rp.position_id=:position_id AND rp.active=1 ORDER BY CASE WHEN rp.sort_order=0 THEN 2147483647 ELSE rp.sort_order END,r.name,r.id");
    $machineDocs = db()->prepare("SELECT md.id, dc.nombre AS name, dc.id AS catalog_id,
        md.fecha_registro AS registration_date, md.fecha_inicio AS start_date, md.fecha_fin AS end_date,
        md.archivo_path AS file_path, COALESCE(u.name, '-') AS registered_by
        FROM (SELECT :client_id AS client_id, :project_id AS project_id, :subject_id AS subject_id) scope
        JOIN maquinaria_documentos_catalogo dc ON 1=1
        LEFT JOIN maquinaria_documentos md ON md.id = (
            SELECT latest.id FROM maquinaria_documentos latest
            WHERE latest.maquinaria_id = scope.subject_id AND latest.documento_id = dc.id
            ORDER BY latest.fecha_registro DESC, latest.id DESC LIMIT 1
        )
        LEFT JOIN users u ON u.id = md.registered_by_user_id
        WHERE (EXISTS (SELECT 1 FROM client_pmi_general_equipment_types ge JOIN maquinaria_tipos_equipo et ON et.id=ge.equipment_id JOIN maquinarias em ON em.equipo COLLATE utf8mb4_unicode_ci=et.nombre COLLATE utf8mb4_unicode_ci WHERE ge.client_id=scope.client_id AND ge.project_id=scope.project_id AND em.id=scope.subject_id)
            AND EXISTS (SELECT 1 FROM client_pmi_general_equipment_type_requirements er JOIN maquinaria_tipos_equipo et ON et.id=er.equipment_id JOIN maquinarias em ON em.equipo COLLATE utf8mb4_unicode_ci=et.nombre COLLATE utf8mb4_unicode_ci WHERE er.client_id=scope.client_id AND er.project_id=scope.project_id AND em.id=scope.subject_id AND er.document_id=dc.id))
          OR (NOT EXISTS (SELECT 1 FROM client_pmi_general_equipment_types ge JOIN maquinaria_tipos_equipo et ON et.id=ge.equipment_id JOIN maquinarias em ON em.equipo COLLATE utf8mb4_unicode_ci=et.nombre COLLATE utf8mb4_unicode_ci WHERE ge.client_id=scope.client_id AND ge.project_id=scope.project_id AND em.id=scope.subject_id)
            AND EXISTS (SELECT 1 FROM client_pmi_general_items gi WHERE gi.client_id=scope.client_id AND gi.project_id=scope.project_id AND gi.category='equipos' AND gi.source_id=dc.id))
        ORDER BY dc.nombre");
    foreach ($habilitations as &$habilitation) {
        if ($habilitation['area'] === 'personal') {
            $workerPositions->execute([$habilitation['subject_id'], $clientId, $projectId, $habilitation['id']]);
            $habilitation['positions'] = $workerPositions->fetchAll();
            $habilitation['documents_by_position'] = [];
            foreach ($habilitation['positions'] as $position) {
                $workerDocs->execute(['client_id' => $clientId, 'project_id' => $projectId, 'subject_id' => $habilitation['subject_id'], 'position_id' => $position['id']]);
                $habilitation['documents_by_position'][(int) $position['id']] = $workerDocs->fetchAll();
                $customDocs->execute(['client_id'=>$clientId, 'project_id'=>$projectId, 'habilitation_id'=>$habilitation['id'], 'position_id'=>$position['id']]);
                $habilitation['documents_by_position'][(int) $position['id']] = array_merge($habilitation['documents_by_position'][(int) $position['id']], $customDocs->fetchAll());
            }
            $habilitation['progress_by_position'] = [];
            foreach ($habilitation['documents_by_position'] as $positionId => $documents) {
                $total = count($documents);
                $complete = 0;
                foreach ($documents as $document) {
                    if (!empty($document['end_date'])) { ++$complete; }
                }
                $habilitation['progress_by_position'][(int) $positionId] = [
                    'total' => $total,
                    'complete' => $complete,
                    'percent' => $total ? (int) round($complete * 100 / $total) : 0,
                ];
            }
            $habilitation['documents'] = $habilitation['positions'] ? $habilitation['documents_by_position'][(int) $habilitation['positions'][0]['id']] : [];
        } else {
            $machineDocs->execute(['client_id' => $clientId, 'project_id' => $projectId, 'subject_id' => $habilitation['subject_id']]);
            $habilitation['documents'] = $machineDocs->fetchAll();
        }
    }
    unset($habilitation);
    $enrichedById = [];
    foreach ($habilitations as $habilitation) $enrichedById[(int) $habilitation['id']] = $habilitation;
    foreach ($selectedCards as $card) {
        $card['members'] = array_map(static fn(array $member): array => $enrichedById[(int) $member['id']], $card['members']);
        $habilitationCards[] = $card;
    }

    $personalFormats = [];
    $personalFormatRecords = [];
    $personalHabilitationIds = array_values(array_map('intval', array_column(array_filter($habilitations,
        static fn(array $h): bool => $h['area'] === 'personal'), 'id')));
    if ($personalHabilitationIds) {
        $formatNames = db()->prepare('SELECT DISTINCT c.id, c.name FROM client_pmi_format_documents d
            JOIN client_pmi_format_catalog c ON c.id = d.catalog_id AND c.client_id = d.client_id AND c.project_id = d.project_id
            WHERE d.client_id = :client_id AND d.project_id = :project_id ORDER BY c.name, c.id');
        $formatNames->execute(['client_id' => $clientId, 'project_id' => $projectId]);
        $personalFormats = $formatNames->fetchAll();
        if ($personalFormats) {
            $idsSql = implode(',', array_fill(0, count($personalHabilitationIds), '?'));
            $savedFormats = db()->prepare("SELECT f.*, COALESCE(u.name, '-') AS registered_by
                FROM client_pmi_habilitation_formats f LEFT JOIN users u ON u.id = f.registered_by_user_id
                WHERE f.habilitation_id IN ($idsSql)");
            $savedFormats->execute($personalHabilitationIds);
            foreach ($savedFormats->fetchAll() as $saved) {
                $personalFormatRecords[(int) $saved['habilitation_id']][(int) $saved['catalog_id']] = $saved;
            }
        }
    }
    // El avance corresponde a todas las filas mostradas: requisitos del puesto y formatos.
    foreach ($habilitationCards as &$card) {
        foreach ($card['members'] as &$member) {
            if ($member['area'] !== 'personal') continue;
            $formatTotal = count($personalFormats);
            $formatComplete = 0;
            foreach ($personalFormats as $format) {
                $savedFormat = $personalFormatRecords[(int) $member['id']][(int) $format['id']] ?? null;
                if (!empty($savedFormat['end_date'])) ++$formatComplete;
            }
            if (!$member['progress_by_position']) {
                $member['progress_by_position'][0] = ['total' => 0, 'complete' => 0, 'percent' => 0];
            }
            foreach ($member['progress_by_position'] as &$progress) {
                $progress['total'] += $formatTotal;
                $progress['complete'] += $formatComplete;
                $progress['percent'] = $progress['total'] ? (int) round($progress['complete'] * 100 / $progress['total']) : 0;
            }
            unset($progress);
        }
        unset($member);
    }
    unset($card);
}
