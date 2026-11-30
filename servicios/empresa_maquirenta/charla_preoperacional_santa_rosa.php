<?php
declare(strict_types=1);
require_once __DIR__ . '/../../includes/security.php';
require_once __DIR__ . '/../../includes/upload.php';
require_once __DIR__ . '/../../config/database.php';
require_any_module_access(['empresa_maquirenta.charla_preoperacional_santa_rosa', 'empresa_maquirenta.seguridad']);

$action = (string)($_GET['action'] ?? $_POST['action'] ?? '');
if (in_array($action, ['add_machinery','save','delete','delete_file'], true)) verify_csrf($_POST['csrf_token'] ?? null);

$turno = (string) ($_POST['turno'] ?? $_GET['turno'] ?? 'dia');
if (!in_array($turno, ['dia', 'noche', 'ambos'], true)) json_response(['ok'=>false,'message'=>'Turno no valido.'],422);
if ($action === 'add_machinery' && $turno === 'ambos') json_response(['ok'=>false,'message'=>'Seleccione Turno Dia o Turno Noche para agregar maquinaria.'],422);
// Validar el turno del elemento antes de leer, modificar o descargar sus registros.
if (in_array($action, ['list','save','download'], true)) {
    $machineId = (int) ($_POST['maquinaria_tipo_id'] ?? $_GET['maquinaria_tipo_id'] ?? 0);
    $scope = db()->prepare('SELECT turno FROM empresa_maquirenta_santa_rosa_charla_preoperacional_maquinarias WHERE id = ? AND estado = 1');
    $scope->execute([$machineId]);
    $actualShift = $scope->fetchColumn();
    if (!$actualShift || ($turno !== 'ambos' && $actualShift !== $turno)) json_response(['ok'=>false,'message'=>'La maquinaria no pertenece al turno seleccionado.'],404);
}
if (in_array($action, ['get','delete','delete_file','file'], true)) {
    $scope = db()->prepare('SELECT m.turno FROM empresa_maquirenta_santa_rosa_charla_preoperacional c JOIN empresa_maquirenta_santa_rosa_charla_preoperacional_maquinarias m ON m.id = c.maquinaria_tipo_id WHERE c.id = ?');
    $scope->execute([(int) ($_POST['id'] ?? $_GET['id'] ?? 0)]);
    $actualShift = $scope->fetchColumn();
    if (!$actualShift || ($turno !== 'ambos' && $actualShift !== $turno)) json_response(['ok'=>false,'message'=>'El registro no pertenece al turno seleccionado.'],404);
}


if ($action === 'list_machinery') {
    $query = db()->prepare("SELECT id,nombre,turno FROM empresa_maquirenta_santa_rosa_charla_preoperacional_maquinarias WHERE estado=1" . ($turno === 'ambos' ? '' : ' AND turno = ?') . ' ORDER BY turno, id');
    $query->execute($turno === 'ambos' ? [] : [$turno]);
    json_response(['ok'=>true, 'rows'=>$query->fetchAll()]);
}
if ($action === 'add_machinery') {
    $name=trim((string)($_POST['nombre']??''));
    if ($name==='') json_response(['ok'=>false,'message'=>'Ingrese el nombre de la maquinaria.'],422);
    if (mb_strlen($name)>150) json_response(['ok'=>false,'message'=>'El nombre no puede superar 150 caracteres.'],422);
    $q=db()->prepare('SELECT id,estado FROM empresa_maquirenta_santa_rosa_charla_preoperacional_maquinarias WHERE LOWER(nombre)=LOWER(:nombre) AND turno=:turno LIMIT 1');$q->execute(['nombre'=>$name,'turno'=>$turno]);$old=$q->fetch();
    if ($old) { if ((int)$old['estado']===1) json_response(['ok'=>false,'message'=>'Esta maquinaria ya existe.'],409); db()->prepare('UPDATE empresa_maquirenta_santa_rosa_charla_preoperacional_maquinarias SET nombre=:nombre,estado=1 WHERE id=:id')->execute(['nombre'=>$name,'id'=>$old['id']]); json_response(['ok'=>true,'id'=>(int)$old['id']]); }
    db()->prepare('INSERT INTO empresa_maquirenta_santa_rosa_charla_preoperacional_maquinarias(nombre,turno) VALUES(:nombre,:turno)')->execute(['nombre'=>$name,'turno'=>$turno]);json_response(['ok'=>true,'id'=>(int)db()->lastInsertId()]);
}
if ($action === 'list') {
    $q=db()->prepare("SELECT i.*,m.nombre AS equipo,m.turno,COALESCE(u.name,'') AS registered_by FROM empresa_maquirenta_santa_rosa_charla_preoperacional i JOIN empresa_maquirenta_santa_rosa_charla_preoperacional_maquinarias m ON m.id=i.maquinaria_tipo_id LEFT JOIN users u ON u.id=i.registered_by_user_id WHERE i.maquinaria_tipo_id=:id ORDER BY i.fecha DESC");$q->execute(['id'=>(int)($_GET['maquinaria_tipo_id']??0)]);json_response(['ok'=>true,'rows'=>$q->fetchAll()]);
}
if ($action === 'get') {
    $q=db()->prepare('SELECT * FROM empresa_maquirenta_santa_rosa_charla_preoperacional WHERE id=:id');$q->execute(['id'=>(int)($_GET['id']??0)]);$row=$q->fetch();if(!$row)json_response(['ok'=>false,'message'=>'No se encontró la charla.'],404);json_response(['ok'=>true,'row'=>$row]);
}
if ($action === 'save') {
    $id=(int)($_POST['id']??0);$machine=(int)($_POST['maquinaria_tipo_id']??0);$fecha=(string)($_POST['fecha']??'');
    if(!$machine||!preg_match('/^\d{4}-\d{2}-\d{2}$/',$fecha))json_response(['ok'=>false,'message'=>'Seleccione una fecha válida.'],422);
    $newPath=null;
    try {
        $file=upload_file($_FILES['adjunto']??[],'empresa_maquirenta_santa_rosa_charla_preoperacional',document_attachment_mimes());$newPath=$file['path'];
        if($id){$q=db()->prepare('SELECT archivo_path FROM empresa_maquirenta_santa_rosa_charla_preoperacional WHERE id=:id AND maquinaria_tipo_id=:machine');$q->execute(['id'=>$id,'machine'=>$machine]);$old=$q->fetch();if(!$old){if($newPath)delete_uploaded_file($newPath);json_response(['ok'=>false,'message'=>'No se encontró la charla.'],404);} $sql='UPDATE empresa_maquirenta_santa_rosa_charla_preoperacional SET fecha=:fecha,observaciones=:obs';$params=['fecha'=>$fecha,'obs'=>trim((string)($_POST['observaciones']??'')),'id'=>$id];if($newPath){$sql.=',archivo_path=:path,archivo_nombre_original=:name';$params['path']=$newPath;$params['name']=$file['name'];}$sql.=' WHERE id=:id';db()->prepare($sql)->execute($params);if($newPath)delete_uploaded_file($old['archivo_path']??null);
        } else {db()->prepare('INSERT INTO empresa_maquirenta_santa_rosa_charla_preoperacional(maquinaria_tipo_id,fecha,observaciones,archivo_path,archivo_nombre_original,registered_by_user_id) VALUES(:machine,:fecha,:obs,:path,:name,:user)')->execute(['machine'=>$machine,'fecha'=>$fecha,'obs'=>trim((string)($_POST['observaciones']??'')),'path'=>$newPath,'name'=>$file['name'],'user'=>(int)(current_user()['id']??0)?:null]);}
        json_response(['ok'=>true]);
    } catch(PDOException $e){if($newPath)delete_uploaded_file($newPath);if($e->getCode()==='23000')json_response(['ok'=>false,'message'=>'Ya existe una charla para esta fecha y maquinaria.'],409);json_response(['ok'=>false,'message'=>'No se pudo guardar la charla.'],400);} catch(Throwable $e){if($newPath)delete_uploaded_file($newPath);json_response(['ok'=>false,'message'=>$e->getMessage()],400);}
}
if ($action==='delete'||$action==='delete_file') {$id=(int)($_POST['id']??0);$q=db()->prepare('SELECT archivo_path FROM empresa_maquirenta_santa_rosa_charla_preoperacional WHERE id=:id');$q->execute(['id'=>$id]);$row=$q->fetch();if(!$row)json_response(['ok'=>false,'message'=>'No se encontró la charla.'],404);if($action==='delete')db()->prepare('DELETE FROM empresa_maquirenta_santa_rosa_charla_preoperacional WHERE id=:id')->execute(['id'=>$id]);else db()->prepare('UPDATE empresa_maquirenta_santa_rosa_charla_preoperacional SET archivo_path=NULL,archivo_nombre_original=NULL WHERE id=:id')->execute(['id'=>$id]);delete_uploaded_file($row['archivo_path']??null);json_response(['ok'=>true]);}
if ($action === 'download') {
    $machine=(int)($_GET['maquinaria_tipo_id']??0);
    $ids=array_values(array_unique(array_filter(array_map('intval',explode(',',(string)($_GET['ids']??''))))));
    if(!$machine)json_response(['ok'=>false,'message'=>'Seleccione una maquinaria.'],422);
    $sql="SELECT i.id,i.fecha,i.archivo_path,i.archivo_nombre_original,m.nombre AS maquinaria FROM empresa_maquirenta_santa_rosa_charla_preoperacional i JOIN empresa_maquirenta_santa_rosa_charla_preoperacional_maquinarias m ON m.id=i.maquinaria_tipo_id WHERE i.maquinaria_tipo_id=:machine AND i.archivo_path IS NOT NULL AND i.archivo_path<>''";
    $params=['machine'=>$machine];
    if($ids){$holders=[];foreach($ids as $index=>$id){$key='id'.$index;$holders[]=':'.$key;$params[$key]=$id;}$sql.=' AND i.id IN ('.implode(',',$holders).')';}
    $q=db()->prepare($sql.' ORDER BY i.fecha DESC');$q->execute($params);$records=$q->fetchAll();
    if(!$records)json_response(['ok'=>false,'message'=>'Los registros elegidos no tienen archivos adjuntos para descargar.'],404);
    $root=realpath(UPLOAD_PATH);$files=[];$machineName=(string)$records[0]['maquinaria'];
    foreach($records as $row){$path=realpath(dirname(__DIR__,2).DIRECTORY_SEPARATOR.$row['archivo_path']);if(!$path||!$root||!str_starts_with($path,$root)||!is_file($path))continue;$original=(string)($row['archivo_nombre_original']?:basename($path));$ext=strtolower(pathinfo($original,PATHINFO_EXTENSION))?:'pdf';$files[]=['path'=>$path,'name'=>'Charla_'.str_replace('-','',$row['fecha']).'.'.$ext];}
    if(!$files)json_response(['ok'=>false,'message'=>'No se encontraron archivos disponibles en el servidor.'],404);
    $content=informes_zip($files);$safe=preg_replace('/[^A-Za-z0-9_-]+/','_',iconv('UTF-8','ASCII//TRANSLIT//IGNORE',$machineName)?:$machineName)?:'maquinaria';
    header('Content-Type: application/zip');header('Content-Disposition: attachment; filename="Charla_preoperacional_'.$safe.'.zip"');header('Content-Length: '.strlen($content));echo $content;exit;
}
if ($action==='file') {$q=db()->prepare('SELECT archivo_path,archivo_nombre_original FROM empresa_maquirenta_santa_rosa_charla_preoperacional WHERE id=:id');$q->execute(['id'=>(int)($_GET['id']??0)]);$row=$q->fetch();$root=realpath(UPLOAD_PATH);$path=$row?realpath(dirname(__DIR__,2).DIRECTORY_SEPARATOR.$row['archivo_path']):false;if(!$path||!$root||!str_starts_with($path,$root)||!is_file($path)){http_response_code(404);exit('Archivo no encontrado.');}$mime=mime_content_type($path)?:'application/octet-stream';header('Content-Type: '.$mime);header('Content-Disposition: '.((int)($_GET['download']??0)===1?'attachment':'inline').'; filename="'.basename((string)($row['archivo_nombre_original']?:$path)).'"');readfile($path);exit;}
json_response(['ok'=>false,'message'=>'Acción no válida.'],400);
function informes_zip(array $files): string
{
    $data='';$central='';$offset=0;$used=[];$count=0;
    foreach($files as $file){$name=(string)$file['name'];$base=pathinfo($name,PATHINFO_FILENAME);$ext=pathinfo($name,PATHINFO_EXTENSION);$n=2;while(isset($used[$name]))$name=$base.'_'.$n++.($ext?'.'.$ext:'');$used[$name]=true;$content=file_get_contents($file['path']);if($content===false)continue;$crc=crc32($content);$size=strlen($content);$parts=getdate((int)filemtime($file['path']));$time=($parts['hours']<<11)|($parts['minutes']<<5)|(int)($parts['seconds']/2);$date=(($parts['year']-1980)<<9)|($parts['mon']<<5)|$parts['mday'];$local=pack('VvvvvvVVVvv',0x04034b50,20,0,0,$time,$date,$crc,$size,$size,strlen($name),0).$name;$data.=$local.$content;$central.=pack('VvvvvvvVVVvvvvvVV',0x02014b50,20,20,0,0,$time,$date,$crc,$size,$size,strlen($name),0,0,0,0,32,$offset).$name;$offset+=strlen($local)+$size;$count++;}
    return $data.$central.pack('VvvvvVVv',0x06054b50,0,0,$count,$count,strlen($central),strlen($data),0);
}
