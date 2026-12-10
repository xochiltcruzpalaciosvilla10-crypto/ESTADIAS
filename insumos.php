<?php
session_start();
date_default_timezone_set('America/Mexico_City');

header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Cache-Control: post-check=0, pre-check=0", false);
header("Pragma: no-cache");

if (!isset($_SESSION['usuario']) && !isset($_SESSION['id_usuario'])) {
    header("Location: login.php");
    exit;
}

$conn = new mysqli("localhost", "root", "", "insumos");
if ($conn->connect_error) { die("Error de conexión: " . $conn->connect_error); }
$conn->set_charset("utf8mb4");

try { $conn->query("ALTER TABLE inventario_insumos ADD COLUMN activo TINYINT(1) NOT NULL DEFAULT 1"); } catch (Throwable $e) {}
try { $conn->query("ALTER TABLE inventario_insumos ADD COLUMN merma DECIMAL(10,2) NOT NULL DEFAULT 0.00"); } catch (Throwable $e) {}
try { $conn->query("ALTER TABLE eventos_insumos ADD COLUMN insumo_id INT NULL"); } catch (Throwable $e) {}
try { $conn->query("ALTER TABLE eventos_insumos ADD COLUMN tipo_evento VARCHAR(50) NULL"); } catch (Throwable $e) {}
try { $conn->query("ALTER TABLE eventos_insumos ADD COLUMN detalle TEXT NULL"); } catch (Throwable $e) {}
try { $conn->query("ALTER TABLE eventos_insumos ADD COLUMN fecha_evento DATETIME DEFAULT CURRENT_TIMESTAMP"); } catch (Throwable $e) {}

$hoy = date('Y-m-d');
$usuario_activo = $_SESSION['usuario'] ?? 'Admin';
$rol_usuario = $_SESSION['rol'] ?? 'admin';

function registrarKardex($conn, $insumo_id, $tipo, $detalle) {
    try {
        $stmtEv = $conn->prepare("INSERT INTO eventos_insumos (insumo_id, tipo_evento, detalle, fecha_evento) VALUES (?, ?, ?, NOW())");
        if ($stmtEv) {
            $stmtEv->bind_param("iss", $insumo_id, $tipo, $detalle);
            $stmtEv->execute();
            $stmtEv->close();
        }
    } catch (Throwable $e) {}
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $accion = $_POST['accion'] ?? '';

    if ($accion === 'modificar') {
        $id = intval($_POST['id']);
        $nombre = mb_convert_case(trim($_POST['nombre']), MB_CASE_TITLE, "UTF-8");
        $categoria = $_POST['categoria'];
        $unidad = $_POST['unidad'];
        $entrada = round(max(0, floatval($_POST['entrada'])), 2);
        $minimo = round(max(0, floatval($_POST['minimo'])), 2);
        $caducidad = (!empty($_POST['fecha_caducidad']) && $_POST['fecha_caducidad'] !== '0000-00-00') ? $_POST['fecha_caducidad'] : null;

        if ($caducidad !== null && $caducidad <= $hoy) {
            echo "<script>alert('Error: No puedes asignar una fecha de caducidad vencida o del día de hoy ($caducidad).'); window.location.href='insumos.php';</script>";
            exit;
        }

        $prev = $conn->query("SELECT nombre, entrada, en_uso, merma FROM inventario_insumos WHERE id = $id")->fetch_assoc();
        $merma_actual = $prev ? floatval($prev['merma']) : 0;
        $max_uso = round(max(0, $entrada - $merma_actual), 2);
        $en_uso = round(min($max_uso, max(0, floatval($_POST['en_uso']))), 2);

        $stmt = $conn->prepare("UPDATE inventario_insumos SET nombre=?, categoria=?, unidad=?, entrada=?, en_uso=?, minimo=?, fecha_caducidad=? WHERE id=?");
        $stmt->bind_param("sssdddsi", $nombre, $categoria, $unidad, $entrada, $en_uso, $minimo, $caducidad, $id);
        
        if ($stmt->execute() && $prev) {
            $detalle = "Modificó '$nombre' ($usuario_activo): Entrada {$prev['entrada']} -> $entrada $unidad | Producción {$prev['en_uso']} -> $en_uso $unidad";
            registrarKardex($conn, $id, 'MODIFICACION', $detalle);
        }
        $stmt->close();
    }

    if ($accion === 'resurtir') {
        $id = intval($_POST['id']);
        $cant_nueva = round(max(0, floatval($_POST['cantidad_resurtir'])), 2);

        $prev = $conn->query("SELECT nombre, unidad, entrada FROM inventario_insumos WHERE id = $id")->fetch_assoc();
        if ($prev && $cant_nueva > 0) {
            $nueva_entrada = round(floatval($prev['entrada']) + $cant_nueva, 2);

            $stmt = $conn->prepare("UPDATE inventario_insumos SET entrada = ? WHERE id = ?");
            $stmt->bind_param("di", $nueva_entrada, $id);
            if ($stmt->execute()) {
                $detalle = "Resurtido de +$cant_nueva {$prev['unidad']} en '{$prev['nombre']}' ($usuario_activo). Entrada: {$prev['entrada']} -> $nueva_entrada {$prev['unidad']}";
                registrarKardex($conn, $id, 'RESURTIDO', $detalle);
            }
            $stmt->close();
        }
    }

    if ($accion === 'merma') {
        $id = intval($_POST['id']);
        $cant_merma = round(max(0, floatval($_POST['cantidad_merma'])), 2);
        $motivo = trim($_POST['motivo_merma'] ?? 'Caducidad / Accidente');

        $prev = $conn->query("SELECT nombre, unidad, entrada, en_uso, merma FROM inventario_insumos WHERE id = $id")->fetch_assoc();
        if ($prev && $cant_merma > 0) {
            $disp_actual = round(max(0, floatval($prev['entrada']) - floatval($prev['en_uso']) - floatval($prev['merma'])), 2);
            $merma_aplicada = round(min($disp_actual, $cant_merma), 2);
            $nueva_merma = round(floatval($prev['merma']) + $merma_aplicada, 2);

            $stmt = $conn->prepare("UPDATE inventario_insumos SET merma = ? WHERE id = ?");
            $stmt->bind_param("di", $nueva_merma, $id);
            if ($stmt->execute()) {
                $detalle = "Merma de $merma_aplicada {$prev['unidad']} en '{$prev['nombre']}' ($usuario_activo). Motivo: $motivo";
                registrarKardex($conn, $id, 'MERMA', $detalle);
            }
            $stmt->close();
        }
    }

    if ($accion === 'eliminar' && $rol_usuario === 'admin') {
        $id = intval($_POST['id']);
        $prev = $conn->query("SELECT nombre FROM inventario_insumos WHERE id = $id")->fetch_assoc();

        $stmt = $conn->prepare("UPDATE inventario_insumos SET activo = 0 WHERE id = ?");
        $stmt->bind_param("i", $id);
        if ($stmt->execute() && $prev) {
            $detalle = "Eliminó '{$prev['nombre']}' ($usuario_activo)";
            registrarKardex($conn, $id, 'BAJA_LOGICA', $detalle);
        }
        $stmt->close();
    }

    header("Location: insumos.php");
    exit;
}

$resultado = $conn->query("SELECT * FROM inventario_insumos WHERE activo = 1 ORDER BY (fecha_caducidad IS NULL) ASC, fecha_caducidad ASC, id ASC");

$insumos = [];
$total = 0; $en_orden = 0; $stock_bajo = 0; $sin_stock = 0; $por_caducar_total = 0;
$limite_caducidad = date('Y-m-d', strtotime('+7 days'));

if ($resultado) {
    while ($fila = $resultado->fetch_assoc()) {
        $merma_fila = floatval($fila['merma'] ?? 0);
        $fila['disponible'] = round(max(0, floatval($fila['entrada']) - floatval($fila['en_uso']) - $merma_fila), 2);
        $tiene_fecha = (!empty($fila['fecha_caducidad']) && $fila['fecha_caducidad'] !== '0000-00-00');
        $fila['caducado'] = ($tiene_fecha && $fila['fecha_caducidad'] <= $hoy);
        $insumos[] = $fila;
        $total++;

        if ($fila['caducado'] || $fila['disponible'] <= 0) { $sin_stock++; }
        elseif ($fila['disponible'] <= floatval($fila['minimo'])) { $stock_bajo++; }
        else { $en_orden++; }

        if ($tiene_fecha && !$fila['caducado'] && $fila['fecha_caducidad'] <= $limite_caducidad) { $por_caducar_total++; }
    }
}
?>

<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>BakeStock | Gestión de Inventario e Insumos</title>
  <style>
    * { box-sizing: border-box; margin: 0; padding: 0; }
    html, body { height: auto !important; min-height: 100vh; overflow-y: auto !important; }
    body { background-color: #7c5e49 !important; color: #292524; font-family: system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif; display: flex !important; overflow-x: hidden; }
    .sidebar { width: 245px; min-height: 100vh; background-color: #382315; color: #e7ddd5; display: flex; flex-direction: column; justify-content: space-between; padding: 1.4rem 1rem; flex-shrink: 0; border-right: 1px solid #5c3e28; }
    .brand { font-size: 1.35rem; font-weight: 800; color: #f5b942; padding: 0 0.5rem 1.15rem; border-bottom: 1px solid #5c3e28; margin-bottom: 1.2rem; }
    .menu-grupo { margin-bottom: 1.25rem; }
    .menu-titulo { font-size: 0.65rem; text-transform: uppercase; letter-spacing: 0.08em; color: #b59e8c; padding: 0 0.25rem; margin-bottom: 0.45rem; font-weight: 700; }
    .menu-item { display: flex; align-items: center; gap: 0.6rem; padding: 0.62rem 0.85rem; border-radius: 0.45rem; color: #f3ece7; text-decoration: none; font-size: 0.82rem; font-weight: 600; margin-bottom: 0.42rem; transition: all 0.2s; cursor: pointer; border: 1px solid #6b4c35; background-color: #452c1b; width: 100%; text-align: left; }
    .menu-item:hover { background-color: #5c3c26; border-color: #8c684c; }
    .menu-item.activo { background-color: #4f3320; color: #ffffff; border: 1px solid #f5b942; }
    .user-box { background: #2d1b0f; border: 1px solid #5c3e28; border-radius: 0.5rem; padding: 0.65rem 0.8rem; margin-bottom: 0.6rem; font-size: 0.76rem; color: #cbb6a5; }
    .user-box strong { display: block; color: #fde68a; font-size: 0.83rem; margin-bottom: 0.1rem; }
    .sidebar-footer { padding-top: 0.85rem; border-top: 1px solid #5c3e28; display: flex; flex-direction: column; gap: 0.2rem; }
    .sidebar-footer .menu-item { background-color: #3d2617; border: 1px solid #5c3e28; }
   .main-area { flex: 1; display: flex; flex-direction: column; min-height: 100vh; padding: 0.85rem 1.25rem 1rem 0.85rem; min-width: 0; background: linear-gradient(rgba(74, 46, 26, 0.75), rgba(74, 46, 26, 0.75)), url('fondo_insumos.jfif') center/cover no-repeat; }
    .top-tabs { display: flex; justify-content: center; flex-wrap: wrap; gap: 0.65rem; margin-bottom: 0.85rem; }
    .tab-btn { background: rgba(255,255,255,0.08); color: #f3ece7; border: 1px solid rgba(255,255,255,0.12); padding: 0.48rem 1.2rem; border-radius: 0.55rem; font-size: 0.84rem; font-weight: 600; cursor: pointer; transition: all 0.2s; }
    .tab-btn:hover { background: #5e402b; color: #ffffff; }
    .tab-btn.activa { background: #ffffff; color: #382315; font-weight: 700; box-shadow: 0 2px 6px rgba(0,0,0,0.22); }
    .content-box { flex: 1; background-color: #f7f4ef; border-radius: 0.85rem; padding: 1.4rem 1.65rem; box-shadow: 0 6px 18px rgba(0, 0, 0, 0.22); display: flex; flex-direction: column; min-width: 0; }
    .panel-header { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 1rem; padding-bottom: 1rem; border-bottom: 1px solid #e2dcd5; margin-bottom: 1.15rem; }
    .panel-header h1 { font-size: 1.5rem; color: #2b1a0f; font-weight: 800; }
    .header-actions { display: flex; flex-wrap: wrap; gap: 0.6rem; }
    .btn-excel { background-color: #16794c; color: #ffffff; border: none; padding: 0.52rem 0.95rem; border-radius: 0.45rem; font-size: 0.81rem; font-weight: 600; cursor: pointer; }
    .btn-excel:hover { background-color: #115e3b; }
    .btn-print { background-color: #5c3c26; color: #ffffff; border: none; padding: 0.52rem 0.95rem; border-radius: 0.45rem; font-size: 0.81rem; font-weight: 600; cursor: pointer; }
    .btn-print:hover { background-color: #382315; }
    .kpi-grid { display: grid; grid-template-columns: repeat(4, 1fr); gap: 0.95rem; margin-bottom: 1.1rem; }
    .kpi-card { background: #ffffff; border: 1.5px solid #e2dcd5; border-left: 5px solid #5c3c26; border-radius: 0.65rem; padding: 0.85rem 1.05rem; font-size: 0.76rem; font-weight: 700; color: #382315; display: flex; align-items: center; justify-content: space-between; cursor: pointer; transition: all 0.25s ease; box-shadow: 0 10px 22px rgba(43, 26, 15, 0.14), 0 3px 6px rgba(43, 26, 15, 0.08); user-select: none; }
    .kpi-card:hover { transform: translateY(-6px); box-shadow: 0 18px 32px rgba(43, 26, 15, 0.22), 0 6px 12px rgba(43, 26, 15, 0.12); }
    .kpi-card.ok { color: #15803d; border-left-color: #16a34a; }
    .kpi-card.bajo { color: #92400e; border-left-color: #f59e0b; }
    .kpi-card.agotado { color: #991b1b; border-left-color: #dc2626; }
    .kpi-card span { font-size: 1.12rem; font-weight: 800; background: #f7f4ef; padding: 0.24rem 0.62rem; border-radius: 0.45rem; }
    .kpi-card.kpi-activa { border: 2px solid #4c3322; border-left-width: 6px; background-color: #fdf8f2; transform: translateY(-2px); }
    .kpi-card.kpi-activa span { background-color: #4c3322; color: #ffffff; }
    .kpi-card.ok.kpi-activa { border-color: #16a34a; background-color: #f0fdf4; }
    .kpi-card.ok.kpi-activa span { background-color: #16a34a; color: #ffffff; }
    .kpi-card.bajo.kpi-activa { border-color: #d97706; background-color: #fffbeb; }
    .kpi-card.bajo.kpi-activa span { background-color: #d97706; color: #ffffff; }
    .kpi-card.agotado.kpi-activa { border-color: #dc2626; background-color: #fef2f2; }
    .kpi-card.agotado.kpi-activa span { background-color: #dc2626; color: #ffffff; }
    .search-bar { width: 100%; background: #ffffff; padding: 0.68rem 1rem; border-radius: 0.5rem; border: 1px solid #d6cec4; margin-bottom: 1.1rem; font-size: 0.84rem; outline: none; }
    .search-bar:focus { border-color: #4c3322; box-shadow: 0 0 0 3px rgba(76, 51, 34, 0.1); }
    .tabla-titulo { font-size: 0.94rem; font-weight: 700; color: #2b1a0f; }
    .tabla-contenedor { flex: 1; width: 100%; background: #ffffff; border-radius: 0.65rem; border: 1px solid #e2dcd5; overflow-x: auto; -webkit-overflow-scrolling: touch; }
    table { width: 100%; border-collapse: collapse; text-align: left; font-size: 0.84rem; }
    th { background-color: #382315; color: #ffffff; font-size: 0.74rem; font-weight: 600; padding: 0.82rem 0.9rem; white-space: nowrap; }
    td { padding: 0.72rem 0.9rem; border-bottom: 1px solid #eee9e3; color: #292524; vertical-align: middle; }
    th.num, td.num { text-align: center; }
    tbody tr:nth-child(even) { background-color: #faf8f5; }
    tbody tr:hover { background-color: #f3ede4; }
    tr.fila-baja { background-color: #fefce8 !important; }
    tr.fila-agotada { background-color: #fef2f2 !important; }
    .unit-tag { display: inline-block; background: #efe9e1; color: #5c3c26; font-size: 0.68rem; font-weight: 700; padding: 0.1rem 0.42rem; border-radius: 0.3rem; margin-left: 0.35rem; }
    .badge { display: inline-flex; align-items: center; gap: 0.25rem; padding: 0.24rem 0.6rem; border-radius: 0.35rem; font-size: 0.69rem; font-weight: 700; text-transform: uppercase; white-space: nowrap; }
    .badge-ok { background: #dcfce7; color: #15803d; border: 1px solid #bbf7d0; }
    .badge-bajo { background: #fef9c3; color: #854d0e; border: 1px solid #fde047; }
    .badge-agotado { background: #fee2e2; color: #991b1b; border: 1px solid #fecaca; }
    .btn-editar { background-color: #4c3322; color: #ffffff; border: none; padding: 0.38rem 0.72rem; border-radius: 0.35rem; font-size: 0.74rem; font-weight: 600; cursor: pointer; margin-right: 0.2rem; }
    .btn-editar:hover { background-color: #382315; }
    .btn-eliminar { background: #8c2d19; color: #ffffff; border: none; padding: 0.38rem 0.62rem; border-radius: 0.35rem; font-size: 0.74rem; font-weight: 600; cursor: pointer; }
    .btn-eliminar:hover { background: #692011; }
    .modal-backdrop { display: none; position: fixed; inset: 0; background: rgba(0, 0, 0, 0.6); align-items: center; justify-content: center; z-index: 999; padding: 1rem; }
    .modal-card { background: #f7f4ef; padding: 1.5rem; border-radius: 0.75rem; width: 100%; max-width: 480px; border: 2px solid #4c3322; max-height: 90vh; overflow-y: auto; }
    .modal-card h3 { margin-bottom: 1rem; color: #2b1a0f; }
    .modal-form { display: flex; flex-direction: column; gap: 0.85rem; }
    .modal-form label { display: block; font-size: 0.8rem; font-weight: 700; color: #382315; margin-bottom: 0.25rem; }
    .modal-form input, .modal-form select { border: 1px solid #d6cec4; border-radius: 0.45rem; padding: 0.55rem 0.75rem; font-size: 0.85rem; width: 100%; outline: none; background-color: #ffffff; }
    .modal-actions { display: flex; justify-content: flex-end; gap: 0.65rem; margin-top: 0.75rem; }
    .modal-actions button { padding: 0.58rem 1.15rem; border-radius: 0.45rem; font-size: 0.84rem; font-weight: 600; cursor: pointer; transition: all 0.25s ease; }
    .modal-actions button[type="button"] { background: #ffffff; color: #382315; border: 1px solid #d6cec4; }
    .modal-actions button[type="button"]:hover { background: #ebe4dc; transform: translateY(-2px); box-shadow: 0 4px 10px rgba(56, 35, 21, 0.12); }
    .modal-actions button[type="submit"] { background: #4c3322; color: #ffffff; border: none; box-shadow: 0 4px 10px rgba(76, 51, 34, 0.25); }
    .modal-actions button[type="submit"]:hover { background: #382315; transform: translateY(-2px); box-shadow: 0 6px 16px rgba(56, 35, 21, 0.38); }
    .modal-actions button:active { transform: scale(0.96); }
    .btn-agregar { background-color: #4c3322; color: #ffffff; border: none; padding: 0.55rem 1.1rem; border-radius: 0.45rem; font-size: 0.82rem; font-weight: 600; cursor: pointer; }
    .btn-agregar:hover { background-color: #382315; }
    .btn-cancelar { background: #ffffff; border: 1px solid #c7b9ae; color: #4c3322; padding: 0.5rem 1rem; border-radius: 0.45rem; font-size: 0.81rem; font-weight: 600; cursor: pointer; }
    .btn-cancelar:hover:not(:disabled) { background: #f3ede4; }
    .btn-cancelar:disabled { opacity: 0.45; cursor: not-allowed; }
    .papel-bitacora {
      background-color: #fffdf7 !important;
      background-image:
        linear-gradient(90deg, transparent 34px, #f2a6a6 34px, #f2a6a6 36px, transparent 36px),
        repeating-linear-gradient(transparent, transparent 27px, #e5dfd3 27px, #e5dfd3 28px);
      background-attachment: local;
      line-height: 28px;
      padding: 6px 16px 14px 48px !important;
      border: 1px solid #dfd7c8 !important;
      border-radius: 4px;
      box-shadow: 0 4px 12px rgba(43, 26, 15, 0.12), inset 0 0 25px rgba(226, 214, 193, 0.35);
      font-family: 'Courier New', Courier, monospace;
      font-size: 0.82rem;
      color: #2b1a0f;
      max-height: 320px;
      overflow-y: auto;
    }
    @media (min-width: 769px) {
      html, body { height: 100vh !important; overflow: hidden !important; }
      .sidebar { height: 100vh; overflow-y: auto; }
      .main-area { height: 100vh; overflow: hidden; }
      .content-box { flex: 1; min-height: 0; overflow: hidden; }
      .tabla-contenedor { flex: 1; overflow-y: auto !important; max-height: 100%; }
      .tabla-contenedor thead th { position: sticky; top: 0; z-index: 10; }
    }
    @media (max-width: 1024px) { .kpi-grid { grid-template-columns: repeat(2, 1fr); } }
    @media (max-width: 768px) {
      body { flex-direction: column !important; }
      .sidebar { width: 100% !important; min-height: auto !important; padding: 1rem; border-right: none; border-bottom: 1px solid #5c3e28; }
      .brand { padding-bottom: 0.75rem; margin-bottom: 0.75rem; font-size: 1.2rem; }
      .menu-grupo { display: flex; flex-wrap: wrap; gap: 0.45rem; margin-bottom: 0.75rem; }
      .menu-titulo { width: 100%; margin-bottom: 0.2rem; }
      .menu-item { width: auto; flex: 1 1 46%; margin-bottom: 0; font-size: 0.78rem; padding: 0.55rem 0.7rem; }
      .sidebar-footer { padding-top: 0.5rem; flex-direction: row; flex-wrap: wrap; gap: 0.45rem; }
      .main-area { padding: 0.75rem !important; width: 100%; }
      .top-tabs { justify-content: flex-start; overflow-x: auto; flex-wrap: nowrap; padding-bottom: 0.35rem; }
      .tab-btn { white-space: nowrap; padding: 0.45rem 0.9rem; font-size: 0.8rem; }
      .content-box { padding: 1rem !important; border-radius: 0.65rem; }
      .panel-header { flex-direction: column; align-items: flex-start; gap: 0.75rem; }
      .panel-header h1 { font-size: 1.25rem; }
      .header-actions { width: 100%; }
      .header-actions button { flex: 1; text-align: center; }
      .kpi-grid { grid-template-columns: 1fr !important; gap: 0.65rem; }
      .modal-form > div[style*="grid-template-columns"] { grid-template-columns: 1fr !important; }
    }
@media print {
  .kpi-grid, .kpi-card, .sidebar, .top-tabs, .header-actions, .search-bar, .col-accion, #banner-compras, #banner-caducar, #controles-paginacion { 
    display: none !important; 
  }
  body { background: #ffffff !important; }
  .main-area { padding: 0; }
  .content-box { box-shadow: none; padding: 0; background: #ffffff; }
  table { width: 100% !important; font-size: 11px; }
}
/* Tabla con esquinas redondeadas y sombra sutil */
#tabla-exportar {
  border-radius: 10px !important;
  overflow: hidden !important;
  box-shadow: 0 4px 14px rgba(74, 46, 27, 0.1) !important;
}
/* 1. TOTAL DE INSUMOS (CAFÉ) */
/* Encabezado fijo al desplazarte */
#tabla-exportar thead th {
  position: sticky !important;
  top: 0 !important;
  z-index: 5 !important;
  letter-spacing: 0.4px;
}
#tabla-exportar.tema-todos tbody tr.fila-impar { background-color: #faf5ef !important; border-bottom: 1px solid #e6d8c8 !important; }
#tabla-exportar.tema-todos tbody tr.fila-par { background-color: #ebd9c5 !important; border-bottom: 1px solid #d9c2a9 !important; }
#tabla-exportar.tema-todos tbody tr:hover { background-color: #e6ccb2 !important; }

/* 2. EN ORDEN - OK (VERDE) */
#tabla-exportar.tema-ok thead th { background-color: #15803d !important; color: #ffffff !important; }
#tabla-exportar.tema-ok tbody tr.fila-impar { background-color: #f0fdf4 !important; border-bottom: 1px solid #d1fae5 !important; }
#tabla-exportar.tema-ok tbody tr.fila-par { background-color: #dcfce7 !important; border-bottom: 1px solid #bbf7d0 !important; }
#tabla-exportar.tema-ok tbody tr:hover { background-color: #bbf7d0 !important; }

/* 3. STOCK BAJO (AMARILLO) */
#tabla-exportar.tema-bajo thead th { background-color: #b45309 !important; color: #ffffff !important; }
#tabla-exportar.tema-bajo tbody tr.fila-impar { background-color: #fffdf5 !important; border-bottom: 1px solid #fef3c7 !important; }
#tabla-exportar.tema-bajo tbody tr.fila-par { background-color: #fef3c7 !important; border-bottom: 1px solid #fde68a !important; }
#tabla-exportar.tema-bajo tbody tr:hover { background-color: #fef08a !important; }

/* 4. SIN STOCK / CAD. (ROJO) */
#tabla-exportar.tema-agotado thead th { background-color: #b91c1c !important; color: #ffffff !important; }
#tabla-exportar.tema-agotado tbody tr.fila-impar { background-color: #fff8f8 !important; border-bottom: 1px solid #fee2e2 !important; }
#tabla-exportar.tema-agotado tbody tr.fila-par { background-color: #fee2e2 !important; border-bottom: 1px solid #fecaca !important; }
#tabla-exportar.tema-agotado tbody tr:hover { background-color: #fecaca !important; }

/* Alineación perfecta de columnas */
#tabla-exportar thead th:first-child,
#tabla-exportar tbody td:first-child {
  text-align: left !important;
  padding-left: 16px !important;
}

#tabla-exportar thead th:not(:first-child):not(:last-child),
#tabla-exportar tbody td:not(:first-child):not(:last-child) {
  text-align: center !important;
  vertical-align: middle !important;
  padding-left: 8px !important;
  padding-right: 8px !important;
}


#tabla-exportar thead th:last-child,
#tabla-exportar tbody td:last-child {
  text-align: center !important;
  vertical-align: middle !important;
}

/* Efecto suave y moderno al pasar el cursor por cada fila */
#tabla-exportar tbody tr {
  transition: background-color 0.25s ease, transform 0.2s ease, box-shadow 0.2s ease;
}

#tabla-exportar tbody tr:hover {
  transform: translateY(-2px);
  box-shadow: 0 4px 12px rgba(74, 46, 27, 0.14);
  position: relative;
  z-index: 2;
}

/* Efecto interactivo en los botones Editar, Merma y Eliminar */
#tabla-exportar tbody td:last-child button,
#tabla-exportar tbody td:last-child a {
  transition: transform 0.18s ease, box-shadow 0.18s ease, filter 0.18s ease;
  cursor: pointer;
}

#tabla-exportar tbody td:last-child button:hover,
#tabla-exportar tbody td:last-child a:hover {
  transform: scale(1.07);
  filter: brightness(1.12);
  box-shadow: 0 3px 8px rgba(0, 0, 0, 0.2);
}

#tabla-exportar tbody td:last-child button:active,
#tabla-exportar tbody td:last-child a:active {
  transform: scale(0.96);
}

/* =========================================================
   MEJORAS VISUALES PARA UN INVENTARIO MODERNO Y ATRACTIVO
   ========================================================= */

/* 1. Tarjetas superiores interactivas */
.kpi-card {
  transition: transform 0.25s cubic-bezier(0.22, 1, 0.36, 1), box-shadow 0.25s ease, border-color 0.25s ease !important;
  cursor: pointer;
}
.kpi-card:hover {
  transform: translateY(-4px);
  box-shadow: 0 10px 22px rgba(74, 46, 27, 0.14) !important;
}
.kpi-card.kpi-activa {
  transform: translateY(-2px);
  box-shadow: 0 6px 16px rgba(74, 46, 27, 0.18) !important;
}

/* =========================================================
   EFECTO MODERNO EN TONOS CAFÉ PARA LA BARRA DE BÚSQUEDA
   ========================================================= */
#buscador {
  border: 2px solid #c4a484 !important;
  border-radius: 10px !important;
  background-color: #ffffff !important;
  box-shadow: 0 3px 10px rgba(74, 46, 27, 0.12) !important;
  transition: all 0.28s cubic-bezier(0.22, 1, 0.36, 1) !important;
}

/* 1. Al pasar el gorro de chef por encima (Hover en café medio) */
#buscador:hover {
  border-color: #6f4427 !important;
  transform: translateY(-2px);
  box-shadow: 0 6px 16px rgba(74, 46, 27, 0.25) !important;
  background-color: #fdf9f5 !important;
}

/* 2. Al darle clic para escribir (Contorno e iluminado café) */
#buscador:focus {
  outline: none !important;
  border-color: #4a2e1b !important; /* Contorno café oscuro */
  transform: translateY(-2px) scale(1.005);
  background-color: #faf3eb !important; /* Fondo crema café suave */
  box-shadow:
    0 0 0 4px rgba(111, 68, 39, 0.35),   /* Halo iluminado en tono café */
    0 8px 22px rgba(74, 46, 27, 0.30) !important;
}

/* 3. Estilo del texto de ayuda (Placeholder en café) */
#buscador::placeholder {
  color: #7c4d2b !important;
  opacity: 0.78;
  transition: opacity 0.25s ease, transform 0.25s ease;
}

#buscador:focus::placeholder {
  opacity: 0.45;
  transform: translateX(6px);
}


/* 3. Animación suave de entrada para las filas de la tabla */
@keyframes aparecerFila {
  from {
    opacity: 0;
    transform: translateY(8px);
  }
  to {
    opacity: 1;
    transform: translateY(0);
  }
}

#tabla-exportar tbody tr.fila-insumo {
  animation: aparecerFila 0.32s ease-out both;
}

/* 4. Barra lateral y pestañas con transiciones fluidas */
.sidebar .menu-item,
.top-tabs .tab-btn {
  transition: transform 0.2s ease, background-color 0.25s ease, box-shadow 0.2s ease !important;
}
.sidebar .menu-item:hover {
  transform: translateX(4px); /* Se desliza un poquito a la derecha */
}
.top-tabs .tab-btn:hover {
  transform: translateY(-2px);
}

/* 5. Barra de desplazamiento (Scrollbar) estilizada en tonos café */
::-webkit-scrollbar {
  width: 8px;
  height: 8px;
}
::-webkit-scrollbar-track {
  background: #f5ebe0;
  border-radius: 10px;
}
::-webkit-scrollbar-thumb {
  background: #8c5a3c;
  border-radius: 10px;
}
::-webkit-scrollbar-thumb:hover {
  background: #4a2e1b;
}

/* =========================================================
   EFECTO DE CONTORNO EN LOS BOTONES DE ACCIONES
   ========================================================= */
#tabla-exportar tbody td:last-child button,
#tabla-exportar tbody td:last-child a {
  border: 2px solid transparent !important;
  transition: all 0.25s ease !important;
}

/* Botón Editar (Contorno crema/dorado) */
#tabla-exportar tbody td:last-child button:first-child:hover {
  border-color: #ebd9c5 !important;
  box-shadow: 0 0 0 3px rgba(74, 46, 27, 0.28) !important;
}

/* Botón Merma (Contorno ámbar brillante) */
#tabla-exportar tbody td:last-child button:nth-child(2):hover {
  border-color: #fde68a !important;
  box-shadow: 0 0 0 3px rgba(217, 119, 6, 0.32) !important;
}

/* Botón Eliminar / Basura (Contorno rojo claro brillante) */
#tabla-exportar tbody td:last-child button:last-child:hover,
#tabla-exportar tbody td:last-child a:last-child:hover {
  border-color: #fecaca !important;
  box-shadow: 0 0 0 3px rgba(185, 28, 28, 0.32) !important;
}

/* =========================================================
   CURSOR DE GORRO DE CHEF BRILLANTE EN TODA LA PANTALLA
   ========================================================= */
html, body, * {
  cursor: none !important;
}

#chef-cursor {
  position: fixed;
  top: 0;
  left: 0;
  width: 34px;
  height: 34px;
  pointer-events: none;
  z-index: 999999;
  transform: translate(-25%, -20%);
  filter: drop-shadow(0 0 6px rgba(250, 204, 21, 0.85)) drop-shadow(0 2px 4px rgba(74, 46, 27, 0.45));
  transition: transform 0.14s ease-out, filter 0.14s ease-out;
}

/* Efecto al hacer clic (se inclina saludando y brilla más fuerte) */
#chef-cursor.clic {
  transform: translate(-25%, -20%) rotate(-18deg) scale(1.22);
  filter: drop-shadow(0 0 12px rgba(253, 224, 71, 1)) drop-shadow(0 0 20px rgba(245, 158, 11, 0.9));
}
/* =========================================================
   ESTILO EJECUTIVO PARA IMPRESIÓN (HOJA LIMPIA)
   ========================================================= */
@media print {
  .sidebar, .top-tabs, .kpi-card, .search-box, 
  button, .btn-editar, .btn-eliminar, #chef-cursor,
  #btn-prev, #btn-next, #texto-pagina,
  #tabla-exportar thead th:last-child,
  #tabla-exportar tbody td:last-child {
    display: none !important;
  }

  .kpi-card:first-child {
    display: none !important;
  }
  body, .main-content, .content-area {
    background: #ffffff !important;
    margin: 0 !important;
    padding: 0 !important;
    width: 100% !important;
    max-width: 100% !important;
  }

  #tabla-exportar tbody tr.fila-insumo {
    display: table-row !important;
  }
}
.search-wrapper {
  position: relative;
  width: 100%;
}

.suggestions-dropdown {
  position: absolute;
  top: 100%;
  left: 0;
  right: 0;
  background: #ffffff;
  border: 1px solid #d6c7b2;
  border-top: none;
  border-radius: 0 0 12px 12px;
  box-shadow: 0 8px 20px rgba(59, 36, 22, 0.15);
  list-style: none;
  margin: 0;
  padding: 6px 0;
  z-index: 999;
  display: none; /* Oculto por defecto */
  max-height: 260px;
  overflow-y: auto;
}

.suggestions-dropdown li {
  padding: 10px 16px;
  cursor: pointer;
  display: flex;
  align-items: center;
  gap: 10px;
  font-size: 14px;
  color: #2b180c;
}

.suggestions-dropdown li:hover {
  background-color: #f7efe2; /* Tono crema suave al pasar el mouse */
}

.suggestions-dropdown li .sug-icon {
  color: #8c735b;
  font-size: 14px;
}

.suggestions-dropdown li strong {
  font-weight: 700;
  color: #000;
}

  </style>

<body>

  <aside class="sidebar">
    <div>
      <div class="brand">🥖 Panel BakeStock</div>
      <div class="menu-grupo">
        <div class="menu-titulo">Inventario de Insumos</div>
      </div>
      <div class="menu-grupo">
        <div class="menu-titulo">Operación Diaria</div>
        <a href="nuevo_insumo.php" class="menu-item">+ Nuevo Insumo</a>
        <button type="button" id="btn-compras" onclick="activarVista('compras', this)" class="menu-item">🛒 Lista de Compras (<?= $stock_bajo + $sin_stock ?>)</button>
        <button type="button" id="btn-caducar" onclick="activarVista('caducar', this)" class="menu-item">⏳ Próximos a Caducar (<?= $por_caducar_total ?>)</button>
        <button type="button" id="btn-menu-mermas" onclick="filtrarMermas(this)" class="menu-item">🗑️ Mermas (<span id="badge-mermas">0</span>)</button>
        <button type="button" class="menu-item" onclick="abrirKardex()">📕 Historial (Kardex)</button>
      </div>
    </div>

    <div>
      <div class="sidebar-footer">
        <a href="menu.php" class="menu-item">Salir a portada</a>
        <a href="logout.php" class="menu-item" onclick="return confirm('¿Seguro que deseas cerrar sesión?')">Cerrar Sesión</a>
      </div>
    </div>
  </aside>

  <main class="main-area">
      <nav class="top-tabs">
      <button type="button" id="btn-todos" class="tab-btn activa" onclick="filtrarCategoria('todas', this); cambiarTemaTabla('tema-todos')">🌾 Todos los Insumos (<?= $total ?>)</button>
      <button type="button" class="tab-btn" onclick="filtrarCategoria('Secos y Harinas', this); cambiarTemaTabla('tema-secos')">Secos y Harinas</button>
      <button type="button" class="tab-btn" onclick="filtrarCategoria('Lácteos y Refrigerados', this); cambiarTemaTabla('tema-lacteos')">Lácteos y Refrigerados</button>
      <button type="button" class="tab-btn" onclick="filtrarCategoria('Rellenos y Decoración', this); cambiarTemaTabla('tema-rellenos')">Rellenos y Decoración</button>
      <button type="button" class="tab-btn" onclick="filtrarCategoria('Empaques', this); cambiarTemaTabla('tema-empaques')">Empaques</button>
    </nav>


    <div class="kpi-grid" style="width: 100%; margin-bottom: 0.85rem;">
      <div class="kpi-card kpi-activa" onclick="filtrarEstadoKPI('todos', this)">TOTAL DE INSUMOS <span id="kpi-total">0</span></div>
      <div class="kpi-card ok" onclick="filtrarEstadoKPI('ok', this)">✅ EN ORDEN (OK) <span id="kpi-ok">0</span></div>
      <div class="kpi-card bajo" onclick="filtrarEstadoKPI('bajo', this)">🟡 STOCK BAJO / POR CAD. <span id="kpi-bajo">0</span></div>
      <div class="kpi-card agotado" onclick="filtrarEstadoKPI('agotado', this)">🚫 SIN STOCK / CADUCADO <span id="kpi-agotado">0</span></div>
    </div>

        <div class="search-wrapper" style="margin-bottom: 1.15rem;">
      <input 
        type="text" 
        id="buscador" 
        class="search-bar" 
        style="width: 100%; background: #ffffff; box-shadow: 0 10px 22px rgba(43, 26, 15, 0.16); margin-bottom: 0;" 
        placeholder="🔍 Escribe para buscar insumo (ej. azúcar, harina, levadura)..."
        autocomplete="off"
      >
      <ul id="sugerenciasLista" class="suggestions-dropdown"></ul>
    </div>

    <div class="content-box">
      <div class="panel-header">
        <h1 id="titulo-vista">Control de Insumos</h1>
        <div class="header-actions">
          <button type="button" onclick="exportarExcel()" class="btn-excel">📥 Exportar Excel</button>
          <button type="button" onclick="window.print()" class="btn-print">🖨️ Imprimir hoja</button>
        </div>
      </div>

      <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:0.5rem; margin-bottom:0.65rem;">
        <h3 id="subtitulo-tabla" class="tabla-titulo">Listado activo de Insumos</h3>
  <span id="info-paginacion" style="font-size:0.78rem; color:#78716c; font-weight:600;"></span>
</div>


      <div class="tabla-contenedor">
        <table id="tabla-exportar" class="tema-todos">
          <thead>
            <tr>
              <th>Insumo</th>
              <th class="num">Entrada</th>
              <th class="num">Disponible</th>
              <th class="num">En uso</th>
              <th class="num">Merma</th>
              <th class="num">Estado</th>
              <th class="num">Caducidad</th>
              <th class="num">Registro</th>
              <th class="col-accion" style="text-align: right;">Acciones</th>
            </tr>
          </thead>
          <tbody>
            <tr id="sin-resultados" style="display: none;">
              <td colspan="9" style="text-align: center; color: #b91c1c; background: #fee2e2; font-weight: 600; padding: 1.5rem;">
                ⚠️ No se encontró ningún insumo que coincida con "<span id="texto-buscado"></span>".
              </td>
            </tr>

            <?php if (empty($insumos)) { ?>
              <tr><td colspan="9" style="text-align:center; color:#8c7a6b; padding:2.5rem;">No hay insumos registrados aún. Haz clic en <strong>"+ Nuevo Insumo"</strong> para registrar el primero.</td></tr>
            <?php } else { ?>
              <?php foreach ($insumos as $item) { 
                $disponible = $item['disponible'];
                
                // Validar que la fecha de caducidad sea real y no '0000-00-00'
                $tieneFechaValida = (!empty($item['fecha_caducidad']) && $item['fecha_caducidad'] !== '0000-00-00');
                $caducado = $tieneFechaValida ? $item['caducado'] : false;
                
                $agotado = $disponible <= 0;
                $bajo = !$agotado && ($disponible <= $item['minimo']);
                $mermaVal = floatval($item['merma'] ?? 0);
                $porCaducar = (!$caducado && $tieneFechaValida && $item['fecha_caducidad'] <= $limite_caducidad);

                $estadoKey = ($caducado || $agotado) ? 'agotado' : (($bajo || $porCaducar) ? 'bajo' : 'ok');
                $necesitaCompra = ($caducado || $agotado || $bajo) ? '1' : '0';
                $claseFila = ($caducado || $agotado) ? 'fila-agotada' : (($bajo || $porCaducar) ? 'fila-baja' : '');
                $unidad = htmlspecialchars($item['unidad']);
                $nombreFormateado = mb_convert_case(trim($item['nombre']), MB_CASE_TITLE, "UTF-8");
                $fechaParaEditar = $tieneFechaValida ? $item['fecha_caducidad'] : '';
              ?>
                <tr class="fila-insumo <?= $claseFila ?>" data-nombre="<?= strtolower(htmlspecialchars($item['nombre'])) ?>" data-categoria="<?= htmlspecialchars($item['categoria']) ?>" data-estado="<?= $estadoKey ?>" data-compra="<?= $necesitaCompra ?>" data-caducar="<?= $porCaducar ? '1' : '0' ?>">
                  <td>
                    <strong style="color:#2b1a0f;"><?= htmlspecialchars($nombreFormateado) ?></strong>
                    <span class="unit-tag"><?= $unidad ?></span>
                    <div style="font-size:0.72rem; color:#78716c; margin-top:0.1rem;"><?= htmlspecialchars($item['categoria']) ?></div>
                  </td>
                  <td class="num" style="font-weight:600; color:#4c3322;"><?= floatval($item['entrada']) ?></td>
                  <td class="num" style="font-weight:800; color:<?= ($caducado || $agotado) ? '#dc2626' : ($bajo ? '#d97706' : '#15803d') ?>;"><?= floatval($disponible) ?></td>
                  <td class="num" style="font-weight:600; color:#57534e;"><?= floatval($item['en_uso']) ?></td>
                  <td class="num" style="font-weight:600; color:<?= $mermaVal > 0 ? '#b91c1c' : '#a8a29e' ?>;"><?= $mermaVal ?></td>
                  <td class="num">
                    <?php if ($caducado) { ?><span class="badge badge-agotado">🚫 CADUCADO</span>
                    <?php } elseif ($agotado) { ?><span class="badge badge-agotado">⚠️ SIN STOCK</span>
                    <?php } elseif ($porCaducar) { ?><span class="badge badge-bajo">⏳ POR CADUCAR</span>
                    <?php } elseif ($bajo) { ?><span class="badge badge-bajo">🟡 STOCK BAJO</span>
                    <?php } else { ?><span class="badge badge-ok">✅ OK</span><?php } ?>
                  </td>
                  <td class="num">
                    <?php if ($tieneFechaValida) { ?>
                      <span style="<?= $porCaducar ? 'color:#b91c1c; font-weight:700; background:#fee2e2; padding:0.18rem 0.48rem; border-radius:0.35rem;' : 'color:#57534e;' ?>"><?= date("d/m/Y", strtotime($item['fecha_caducidad'])) ?><?= $porCaducar ? ' ⏳' : '' ?></span>
                    <?php } else { ?><span style="color:#a8a29e;">Sin fecha</span><?php } ?>
                  </td>
                  <td class="num" style="color:#57534e; font-size:0.8rem;"><?= date("d/m/Y H:i", strtotime($item['fecha_registro'])) ?></td>
                  <td class="col-accion" style="text-align: right; white-space: nowrap;">
                    <button type="button" class="btn-editar" onclick="abrirModificar('<?= $item['id'] ?>', '<?= htmlspecialchars($item['nombre'], ENT_QUOTES) ?>', '<?= htmlspecialchars($item['categoria'], ENT_QUOTES) ?>', '<?= htmlspecialchars($item['unidad'], ENT_QUOTES) ?>', '<?= $item['entrada'] ?>', '<?= $item['en_uso'] ?>', '<?= $item['minimo'] ?>', '<?= $fechaParaEditar ?>')">Editar</button>

                    <?php if ($disponible > 0) { ?>
                      <button type="button" class="btn-editar" style="background-color:#b45309;" onclick="abrirMerma('<?= $item['id'] ?>', '<?= htmlspecialchars($item['nombre'], ENT_QUOTES) ?>', '<?= $disponible ?>', '<?= htmlspecialchars($item['unidad'], ENT_QUOTES) ?>')">Merma</button>
                    <?php } else { ?>
                      <button type="button" class="btn-editar" disabled style="background-color:#9ca3af; opacity:0.6; cursor:not-allowed;" title="Sin stock disponible para registrar merma">Merma</button>
                    <?php } ?>

                    <?php if ($rol_usuario === 'admin') { ?>
                      <form method="POST" style="display:inline;" onsubmit="return confirm('¿Desactivar este insumo del listado activo? (Se conservará en el historial)')">
                        <input type="hidden" name="accion" value="eliminar">
                        <input type="hidden" name="id" value="<?= $item['id'] ?>">
                        <button type="submit" class="btn-eliminar" title="Borrado lógico (Solo Admin)">🗑️</button>
                      </form>
                    <?php } ?>
                  </td>
                </tr>

              <?php } ?>
            <?php } ?>
          </tbody>

        </table>
      </div>

      <div style="display: flex; justify-content: space-between; align-items: center; margin-top: 1rem; padding-top: 0.85rem; border-top: 1px solid #e2dcd5;">
        <span id="texto-pagina" style="font-size: 0.85rem; font-weight: 700; color: #4c3322;"></span>
        <div style="display: flex; gap: 0.5rem;">
          <button type="button" id="btn-prev" onclick="cambiarPagina(-1)" style="padding: 0.45rem 0.9rem; border-radius: 0.45rem; border: 1.5px solid #5c3c26; background: #ffffff; color: #382315; font-weight: 700; cursor: pointer;">⬅ Anterior</button>
          <button type="button" id="btn-next" onclick="cambiarPagina(1)" style="padding: 0.45rem 0.9rem; border-radius: 0.45rem; border: none; background: #5c3c26; color: #ffffff; font-weight: 700; cursor: pointer;">Siguiente ➡</button>
        </div>
      </div>

    </div>
  </main>
    <div id="modal-modificar" class="modal-backdrop">
    <div class="modal-card">
      <h3>✏️ Modificar Insumo</h3>
      <form method="POST" action="insumos.php" class="modal-form" autocomplete="off">

        <input type="hidden" name="accion" value="modificar">
        <input type="hidden" name="id" id="mod-id">
        <div>
          <label for="mod-nombre">Nombre del insumo:</label>
          <input type="text" id="mod-nombre" name="nombre" required>
        </div>
        <div style="display:grid; grid-template-columns:1fr 1fr; gap:0.75rem;">
          <div>
            <label for="mod-categoria">Categoría:</label>
            <select id="mod-categoria" name="categoria">
              <option value="Secos y Harinas">Secos y Harinas</option>
              <option value="Lácteos y Refrigerados">Lácteos y Refrigerados</option>
              <option value="Rellenos y Decoración">Rellenos y Decoración</option>
              <option value="Empaques">Empaques</option>
            </select>
          </div>
          <div>
            <label for="mod-unidad">Unidad:</label>
            <select id="mod-unidad" name="unidad">
              <option value="bultos">Bultos</option>
              <option value="kg">Kilogramos (kg)</option>
              <option value="L">Litros (L)</option>
              <option value="pzas">Piezas / Huevos</option>
            </select>
          </div>
        </div>
        <div style="display:grid; grid-template-columns:1fr 1fr 1fr; gap:0.65rem;">
          <div>
            <label for="mod-entrada">Entrada total:</label>
            <input type="number" id="mod-entrada" name="entrada" step="0.01" min="0" required>
          </div>
          <div>
            <label for="mod-en-uso">En uso (Prod.):</label>
            <input type="number" id="mod-en-uso" name="en_uso" step="0.01" min="0" required>
          </div>
          <div>
            <label for="mod-minimo">Mínimo alerta:</label>
            <input type="number" id="mod-minimo" name="minimo" step="0.01" min="0" required>
          </div>
        </div>
        <div>
          <label for="mod-caducidad">Fecha de caducidad:</label>
          <input type="text" id="mod-caducidad" name="fecha_caducidad" placeholder="dd/mm/aaaa (ej. 15/06/2027)" maxlength="10" autocomplete="off">
        </div>
                  <div class="modal-actions" style="display: flex; justify-content: space-between; align-items: center; gap: 0.5rem; width: 100%; margin-top: 1rem;">
          <button type="button" id="btn-resurtir-modal" style="background-color:#15803d; color:#ffffff; border:none; padding:0.6rem 1rem; border-radius:0.45rem; font-weight:700; cursor:pointer;">
            + Resurtir
          </button>

          <div style="display: flex; gap: 0.5rem; margin-left: auto;">
            <button type="button" onclick="cerrarModificar()">Cancelar</button>
            <button type="submit">Guardar Cambios</button>
          </div>
        </div>



      </form>
    </div>
  </div>

   <div id="modal-merma" class="modal-backdrop">
    <div class="modal-card">
      <h3>⚠️ Registrar Merma / Baja por Desperdicio</h3>
      <form method="POST" action="insumos.php" class="modal-form">
        <input type="hidden" name="accion" value="merma">
        <input type="hidden" name="id" id="merma-id">
        <div><label>Insumo afectado:</label><input type="text" id="merma-nombre" readonly style="background:#eee9e3; font-weight:700;"></div>
        <div><label id="label-cant-merma">Cantidad a dar de baja:</label><input type="number" name="cantidad_merma" id="merma-cantidad" step="0.01" min="0.01" required></div>
        <div>
          <label>Motivo de la merma:</label>
          <select name="motivo_merma">
            <option value="Producto caducado">Producto caducado</option>
            <option value="Accidente / Derrame en cocina">Accidente / Derrame en cocina</option>
            <option value="Mal estado / Humedad">Mal estado / Humedad</option>
            <option value="Ajuste de inventario físico">Ajuste de inventario físico</option>
          </select>
        </div>
      </form>
    </div>
  </div>
  <div id="modal-resurtir" class="modal-backdrop">
    <div class="modal-card">
      <h3 style="color:#15803d;">📦 Resurtir Insumo</h3>
      <p id="resurtir-subtitulo" style="font-size:0.85rem; color:#57534e; margin-bottom:0.85rem;"></p>
      <form method="POST" action="insumos.php" class="modal-form">
      <form method="POST" action="insumos.php" class="modal-form" onsubmit="guardarVolverModificar()">

        <input type="hidden" name="accion" value="resurtir">
        <input type="hidden" name="id" id="resurtir-id">
        <div>
          <label>Cantidad que llegó:</label>
          <input type="number" name="cantidad_resurtir" id="resurtir-cantidad" step="0.01" min="0.01" placeholder="Ej. 10" required>
        </div>
        <div class="modal-actions">
          <button type="button" class="btn-cancelar" onclick="cerrarResurtir()">Cancelar</button>
          <button type="submit" class="btn-guardar" style="background-color:#15803d;">Sumar al Inventario</button>
        </div>
      </form>
    </div>
  </div>

  <div id="modal-kardex" class="modal-backdrop">
    <div class="modal-card" style="max-width: 650px;">
      <h3>📜 Bitácora de Movimientos (Kardex)</h3>
            <div class="papel-bitacora">
        <?php
        $evRes = null;
        try { $evRes = $conn->query("SELECT * FROM eventos_insumos ORDER BY id DESC LIMIT 25"); } catch (Throwable $e) {}
        
        if ($evRes && $evRes->num_rows > 0) {
          $fecha_actual = "";
          $meses = ['01'=>'Ene', '02'=>'Feb', '03'=>'Mar', '04'=>'Abr', '05'=>'May', '06'=>'Jun', '07'=>'Jul', '08'=>'Ago', '09'=>'Sep', '10'=>'Oct', '11'=>'Nov', '12'=>'Dic'];

          while ($ev = $evRes->fetch_assoc()) {
            $desc = htmlspecialchars($ev['detalle'] ?? '');
            $fEv = $ev['fecha_evento'] ?? '';

            $timestamp = strtotime($fEv);
            $dia_clave = date('Y-m-d', $timestamp);
            $hora = date('h:i a', $timestamp);

            if ($dia_clave !== $fecha_actual) {
              $fecha_actual = $dia_clave;
              $dia_num = date('d', $timestamp);
              $mes_txt = $meses[date('m', $timestamp)] ?? date('m', $timestamp);
              $anio_num = date('Y', $timestamp);
              $fecha_bonita = "$dia_num $mes_txt $anio_num";

              if ($dia_clave === date('Y-m-d')) {
                $titulo_fecha = "Hoy ($fecha_bonita)";
              } elseif ($dia_clave === date('Y-m-d', strtotime('-1 day'))) {
                $titulo_fecha = "Ayer ($fecha_bonita)";
              } else {
                $titulo_fecha = $fecha_bonita;
              }

              echo "<div style='font-weight: 700; color: #3e2723; margin-top: 14px; margin-bottom: 6px; padding-bottom: 3px; border-bottom: 1px solid #cbbba8; font-size: 0.92rem;'>📅 $titulo_fecha</div>";
            }

            $desc = preg_replace('/^(Eliminó|Desactivó \(borrado lógico\))/', '<strong style="color: #dc2626;">Eliminó</strong>', $desc);
            $desc = preg_replace('/^(Agregó|Registró)/', '<strong style="color: #16a34a;">Agregó</strong>', $desc);
            $desc = preg_replace('/^(Modificó)/', '<strong style="color: #d97706;">Modificó</strong>', $desc);
            $desc = preg_replace('/^(Merma)/', '<strong style="color: #9333ea;">Merma</strong>', $desc);

            echo "<div style='padding: 5px 0 5px 8px; border-bottom: 1px dashed #e2d9ce; font-size: 0.85rem; line-height: 1.4;'>";
            echo " • <strong>$hora</strong> — $desc";
            echo "</div>";
          }
        } else {
          echo "<p style='color:#78716c; text-align:center; padding:1rem;'>Aún no hay movimientos registrados. Realiza una modificación o merma para auditarlo aquí.</p>";
        }
        ?>
      </div>

      <div class="modal-actions" style="margin-top:1rem;">
        <button type="button" onclick="exportarKardex()" class="btn-excel" style="border:none;">📥 Descargar Bitácora (CSV)</button>
        <button type="button" onclick="cerrarKardex()">Cerrar</button>
      </div>
    </div>
  </div>

  <div id="modal-alertas-inicio" class="modal-backdrop">
    <div class="modal-card" style="max-width: 520px;">
      <h3>🔔 Avisos Importantes del Inventario</h3>
      <div style="display:flex; flex-direction:column; gap:0.85rem; margin-bottom:1rem;">
        <div id="banner-compras" style="display:none; background:#fffbeb; border:1px solid #fde68a; border-left:5px solid #f59e0b; color:#92400e; padding:0.85rem 1rem; border-radius:0.6rem; justify-content:space-between; align-items:center; gap:0.75rem; font-size:0.82rem;">
          <div style="line-height:1.4;"><strong>🛒 Necesitas comprar:</strong> <span id="texto-compras"></span></div>
          <button type="button" onclick="cerrarAlertasInicio(); activarVista('compras', document.getElementById('btn-compras'))" style="background:#d97706; color:#fff; border:none; padding:0.45rem 0.8rem; border-radius:0.4rem; font-size:0.76rem; font-weight:700; cursor:pointer; white-space:nowrap;">Ver Compras</button>
        </div>
        <div id="banner-caducar" style="display:none; background:#fef2f2; border:1px solid #fecaca; border-left:5px solid #dc2626; color:#991b1b; padding:0.85rem 1rem; border-radius:0.6rem; justify-content:space-between; align-items:center; gap:0.75rem; font-size:0.82rem;">
          <div style="line-height:1.4;"><strong>⏳ Atención en caducidad:</strong> <span id="texto-caducar"></span></div>
          <button type="button" onclick="cerrarAlertasInicio(); activarVista('caducar', document.getElementById('btn-caducar'))" style="background:#dc2626; color:#fff; border:none; padding:0.45rem 0.8rem; border-radius:0.4rem; font-size:0.76rem; font-weight:700; cursor:pointer; white-space:nowrap;">Ver Caducidad</button>
        </div>
      </div>
      <div class="modal-actions">
        <button type="button" onclick="cerrarAlertasInicio()">Entendido</button>
      </div>
    </div>
  </div>
<script>
    let categoriaActual = 'todas';
    let vistaActual = 'todos';
    let paginaActual = 1;
    const filasPorPagina = 10;

    // Muestra u oculta el botón + Resurtir según la vista
    function actualizarVisibilidadResurtir(mostrar) {
      document.querySelectorAll('.btn-resurtir-fila').forEach(btn => {
        btn.style.display = mostrar ? 'inline-block' : 'none';
      });
    }

    function ponerTemaTabla(tema) {
      const tabla = document.getElementById('tabla-exportar');
      if (!tabla) return;
      tabla.classList.remove('tema-todos', 'tema-ok', 'tema-bajo', 'tema-agotado');
      tabla.classList.add(tema);
    }

    function alternarModoNormal(esNormal) {
      const primeraTarjeta = document.querySelector('.kpi-card');
      if (primeraTarjeta && primeraTarjeta.parentElement) {
        primeraTarjeta.parentElement.style.display = esNormal ? '' : 'none';
      }
      document.querySelectorAll('.top-tabs .tab-btn').forEach(btn => {
        if (btn.id !== 'btn-todos') {
          btn.style.display = esNormal ? '' : 'none';
        }
      });
    }

    function filtrarCategoria(categoria, boton) {
      categoriaActual = categoria;
      vistaActual = 'todos';
      alternarModoNormal(true);
      ponerTemaTabla('tema-todos');
      actualizarVisibilidadResurtir(false);

      document.querySelectorAll('.tab-btn').forEach(b => b.classList.remove('activa'));
      if (boton) boton.classList.add('activa');
      document.querySelectorAll('.sidebar .menu-item').forEach(b => b.classList.remove('activo'));
      const btnTodos = document.getElementById('btn-todos');
      if (btnTodos) btnTodos.classList.add('activo');
      document.querySelectorAll('.kpi-card').forEach(c => c.classList.remove('kpi-activa'));
      const primeraKpi = document.querySelector('.kpi-card');
      if (primeraKpi) primeraKpi.classList.add('kpi-activa');
      const tituloVista = document.getElementById('titulo-vista');
      if (tituloVista) tituloVista.textContent = categoria === 'todas' ? 'Control de Insumos' : 'Insumos: ' + categoria;
      aplicarFiltros(true);
    }

    function activarVista(vista, boton) {
      vistaActual = vista;
      categoriaActual = 'todas';
      alternarModoNormal(vista === 'todos');
      ponerTemaTabla('tema-todos');
      document.querySelectorAll('.tab-btn').forEach(b => b.classList.remove('activa'));

      if (vista !== 'todos') {
        const tabTodos = document.getElementById('btn-todos');
        if (tabTodos) tabTodos.classList.add('activa');
      }

      document.querySelectorAll('.sidebar .menu-item').forEach(b => b.classList.remove('activo'));
      if (boton) boton.classList.add('activo');
      document.querySelectorAll('.kpi-card').forEach(c => c.classList.remove('kpi-activa'));
      const primeraKpi = document.querySelector('.kpi-card');
      if (primeraKpi) primeraKpi.classList.add('kpi-activa');
      const titulos = {
        'todos': 'Control de Insumos',
        'compras': '🛒 Lista de Compras (Stock Bajo, Sin Stock o Caducado)',
        'caducar': '⏳ Insumos Próximos a Caducar (7 días)'
      };
      const tituloVista = document.getElementById('titulo-vista');
      if (tituloVista) tituloVista.textContent = titulos[vista] || 'Control de Insumos';

      // Muestra + Resurtir SOLO en Lista de Compras
      actualizarVisibilidadResurtir(vista === 'compras');

      aplicarFiltros(true);
    }

    function filtrarMermas(boton) {
      vistaActual = 'mermas';
      categoriaActual = 'todas';
      alternarModoNormal(false);
      ponerTemaTabla('tema-todos');
      actualizarVisibilidadResurtir(false);

      document.querySelectorAll('.tab-btn').forEach(b => b.classList.remove('activa'));

      const tabTodos = document.getElementById('btn-todos');
      if (tabTodos) tabTodos.classList.add('activa');

      document.querySelectorAll('.sidebar .menu-item').forEach(b => b.classList.remove('activo'));
      if (boton) boton.classList.add('activo');
      const tituloVista = document.getElementById('titulo-vista');
      if (tituloVista) tituloVista.textContent = '🗑️ Insumos con Merma Registrada';
      aplicarFiltros(true);
    }

    function filtrarEstadoKPI(estado, tarjeta) {
      vistaActual = estado;
      actualizarVisibilidadResurtir(false);

      document.querySelectorAll('.kpi-card').forEach(c => c.classList.remove('kpi-activa'));
      if (tarjeta) tarjeta.classList.add('kpi-activa');

      if (estado === 'todos') ponerTemaTabla('tema-todos');
      else if (estado === 'ok') ponerTemaTabla('tema-ok');
      else if (estado === 'bajo') ponerTemaTabla('tema-bajo');
      else if (estado === 'agotado') ponerTemaTabla('tema-agotado');

      aplicarFiltros(true);
    }

    function cambiarPagina(delta) {
      paginaActual += delta;
      aplicarFiltros(false);
    }
    function aplicarFiltros(resetearPagina = true) {
      if (resetearPagina) paginaActual = 1;
      const inputBuscador = document.getElementById('buscador');
      const texto = inputBuscador ? inputBuscador.value.toLowerCase().trim().normalize("NFD").replace(/[\u0300-\u036f]/g, "") : '';
      const filas = Array.from(document.querySelectorAll('.fila-insumo'));
      
      const tbody = document.querySelector('#tabla-exportar tbody');
      if (tbody) {
        filas.sort((a, b) => a.dataset.nombre.localeCompare(b.dataset.nombre, 'es'));
        filas.forEach(f => tbody.appendChild(f));
      }

      let contTotal = 0, contOk = 0, contBajo = 0, contAgotado = 0, contMermas = 0;
      let listaCompras = [], listaCaducar = [], filasCoincidentes = [];

      filas.forEach(fila => {
        const coincideTexto = fila.dataset.nombre.normalize("NFD").replace(/[\u0300-\u036f]/g, "").startsWith(texto);
        const coincideCat = (categoriaActual === 'todas') || (fila.dataset.categoria === categoriaActual);
        const celdas = fila.querySelectorAll('td');
        const tieneMerma = parseFloat(celdas.item(4).innerText) > 0;

        if (tieneMerma) contMermas++;

        if (coincideCat) {
          contTotal++;
          const nombreReal = fila.querySelector('td strong').innerText;
          const unidadTag = fila.querySelector('.unit-tag').innerText;
          const dispTexto = celdas.item(2).innerText + ' ' + unidadTag;
          if (fila.dataset.estado === 'agotado') { contAgotado++; listaCompras.push(`${nombreReal} (Sin stock/Cad.)`); }
          else if (fila.dataset.estado === 'bajo') { contBajo++; listaCompras.push(`${nombreReal} (Quedan ${dispTexto})`); }
          else { contOk++; }

          if (fila.dataset.caducar === '1') {
            const fechaTexto = celdas.item(6).innerText.replace('⏳', '').trim();
            listaCaducar.push(`${nombreReal} (${fechaTexto})`);
          }
        }

        let coincideVista = true;
        if (vistaActual === 'compras') coincideVista = (fila.dataset.compra === '1');
        if (vistaActual === 'caducar') coincideVista = (fila.dataset.caducar === '1');
        if (vistaActual === 'ok') coincideVista = (fila.dataset.estado === 'ok');
        if (vistaActual === 'bajo') coincideVista = (fila.dataset.estado === 'bajo');
        if (vistaActual === 'agotado') coincideVista = (fila.dataset.estado === 'agotado');
        if (vistaActual === 'mermas') coincideVista = tieneMerma;

        if (coincideTexto && coincideCat && coincideVista) {
          filasCoincidentes.push(fila);
        } else {
          fila.style.display = 'none';
        }
      });

      const badgeMermas = document.getElementById('badge-mermas');
      if (badgeMermas) badgeMermas.textContent = contMermas;

      const totalPaginas = Math.max(1, Math.ceil(filasCoincidentes.length / filasPorPagina));
      if (paginaActual > totalPaginas) paginaActual = totalPaginas;
      if (paginaActual < 1) paginaActual = 1;

      const inicio = (paginaActual - 1) * filasPorPagina;
      const fin = inicio + filasPorPagina;
      let visiblesEnPagina = 0;

      filasCoincidentes.forEach((fila, idx) => {
        if (idx >= inicio && idx < fin) {
          fila.style.display = '';
          visiblesEnPagina++;
        } else {
          fila.style.display = 'none';
        }
      });

      const subtituloTabla = document.getElementById('subtitulo-tabla');
      if (subtituloTabla) {
        const subtitulos = {
          'todos': 'Listado activo de Insumos',
          'compras': 'Listado de insumos por resurtir',
          'caducar': 'Listado de insumos próximos a vencer',
          'mermas': 'Listado de insumos con merma',
          'ok': 'Listado de insumos con stock óptimo',
          'bajo': 'Listado de insumos con stock bajo',
          'agotado': 'Listado de insumos agotados o caducados'
        };
        subtituloTabla.textContent = subtitulos[vistaActual] || 'Listado activo de Insumos';
      }

      const infoPaginacion = document.getElementById('info-paginacion');
      if (infoPaginacion) {
        infoPaginacion.textContent = `Mostrando ${visiblesEnPagina} de ${filasCoincidentes.length}`;
      }

      const textoPagina = document.getElementById('texto-pagina');
      if (textoPagina) textoPagina.textContent = `Página ${paginaActual} de ${totalPaginas} (${filasCoincidentes.length} registros)`;

      const btnPrev = document.getElementById('btn-prev');
      if (btnPrev) btnPrev.disabled = (paginaActual <= 1);

      const btnNext = document.getElementById('btn-next');
      if (btnNext) btnNext.disabled = (paginaActual >= totalPaginas);

      const filaSinResultados = document.getElementById('sin-resultados');
      if (filaSinResultados) {
        if (filas.length > 0 && filasCoincidentes.length === 0) {
          const textoBuscado = document.getElementById('texto-buscado');
          if (textoBuscado) textoBuscado.textContent = (inputBuscador ? inputBuscador.value.trim() : '') || 'este filtro';
          filaSinResultados.style.display = '';
        } else {
          filaSinResultados.style.display = 'none';
        }
      }

      const kpiTotal = document.getElementById('kpi-total');
      if (kpiTotal) kpiTotal.textContent = contTotal;

      const kpiOk = document.getElementById('kpi-ok');
      if (kpiOk) kpiOk.textContent = contOk;

      const kpiBajo = document.getElementById('kpi-bajo');
      if (kpiBajo) kpiBajo.textContent = contBajo;

      const kpiAgotado = document.getElementById('kpi-agotado');
      if (kpiAgotado) kpiAgotado.textContent = contAgotado;

      const bannerCompras = document.getElementById('banner-compras');
      if (bannerCompras) {
        if (listaCompras.length > 0) {
          const textoCompras = document.getElementById('texto-compras');
          if (textoCompras) textoCompras.textContent = listaCompras.join(', ');
          bannerCompras.style.display = 'flex';
        } else { bannerCompras.style.display = 'none'; }
      }

      const bannerCaducar = document.getElementById('banner-caducar');
      if (bannerCaducar) {
        if (listaCaducar.length > 0) {
          const textoCaducar = document.getElementById('texto-caducar');
          if (textoCaducar) textoCaducar.textContent = listaCaducar.join(', ');
          bannerCaducar.style.display = 'flex';
        } else { bannerCaducar.style.display = 'none'; }
      }

      let indiceVisible = 0;
      filas.forEach(fila => {
        fila.classList.remove('fila-impar', 'fila-par');
        if (fila.style.display !== 'none') {
          indiceVisible++;
          fila.classList.add(indiceVisible % 2 === 1 ? 'fila-impar' : 'fila-par');
        }
      });
    }

    const bus = document.getElementById('buscador');
    if (bus) bus.addEventListener('input', () => aplicarFiltros(true));

        function abrirModificar(id, nombre, categoria, unidad, entrada, enUso, minimo, caducidad) {
      document.getElementById('modal-modificar').style.display = 'flex';
      document.getElementById('mod-id').value = id;
      document.getElementById('mod-nombre').value = nombre;
      document.getElementById('mod-categoria').value = categoria;
      document.getElementById('mod-unidad').value = unidad;
      document.getElementById('mod-entrada').value = entrada;
      document.getElementById('mod-en-uso').value = enUso;
      document.getElementById('mod-minimo').value = minimo;

      // Conecta el botón verde de adentro con este insumo
      const btnResurtirModal = document.getElementById('btn-resurtir-modal');
      if (btnResurtirModal) {
        btnResurtirModal.onclick = function() {
          cerrarModificar();
          abrirResurtir(id, nombre, unidad);
        };
      }

      let fechaMostrar = '';
      if (caducidad && caducidad.includes('-')) {
        fechaMostrar = caducidad.split('-').reverse().join('/');
      }
      const campoCad = document.getElementById('mod-caducidad');
      if (campoCad) campoCad.value = fechaMostrar;
    }


    function cerrarModificar() { document.getElementById('modal-modificar').style.display = 'none'; }

    function validarFechaCalendario(fechaStr) {
      if (!/^\d{2}\/\d{2}\/\d{4}$/.test(fechaStr)) return false;

      const partes = fechaStr.split('/');
      const dia = parseInt(partes[0], 10);
      const mes = parseInt(partes[1], 10);
      const anio = parseInt(partes[2], 10);

      if (mes < 1 || mes > 12 || anio < 2024 || anio > 2100) return false;

      const fechaPrueba = new Date(anio, mes - 1, dia);
      return (
        fechaPrueba.getFullYear() === anio &&
        fechaPrueba.getMonth() === mes - 1 &&
        fechaPrueba.getDate() === dia
      );
    }

    const inpModCad = document.getElementById('mod-caducidad');
    if (inpModCad) {
      inpModCad.addEventListener('input', function() {
        let v = this.value.replace(/\D/g, '').slice(0, 8);
        if (v.length >= 5) this.value = v.slice(0, 2) + '/' + v.slice(2, 4) + '/' + v.slice(4);
        else if (v.length >= 3) this.value = v.slice(0, 2) + '/' + v.slice(2);
        else this.value = v;
      });

      inpModCad.closest('form').addEventListener('submit', function(e) {
        const val = inpModCad.value.trim();
        if (val !== '') {
          if (!validarFechaCalendario(val)) {
            e.preventDefault();
            alert('⚠️ Error: La fecha "' + val + '" no existe en el calendario.\nRevisa el día y el mes (ej. 15/06/2027).');
            inpModCad.focus();
            return;
          }

          const [d, m, a] = val.split('/').map(Number);
          const fechaIngresada = new Date(a, m - 1, d);
          const hoy = new Date();
          hoy.setHours(0, 0, 0, 0);

          if (fechaIngresada < hoy) {
            const confirmarVencida = confirm('⏳ Aviso: La fecha "' + val + '" ya pasó (el insumo aparecerá como CADUCADO).\n\n¿Seguro que deseas guardarla así?');
            if (!confirmarVencida) {
              e.preventDefault();
              inpModCad.focus();
              return;
            }
          }

          inpModCad.value = val.split('/').reverse().join('-');
        }
      });
    }
    function abrirMerma(id, nombre, disponible, unidad) {
      document.getElementById('merma-id').value = id;
      document.getElementById('merma-nombre').value = nombre;
      const inputCant = document.getElementById('merma-cantidad');
      inputCant.max = disponible;
      inputCant.value = '';
      document.getElementById('label-cant-merma').textContent = `Cantidad a dar de baja (Máx: ${disponible} ${unidad}):`;
      document.getElementById('modal-merma').style.display = 'flex';
    }

    function cerrarMerma() { document.getElementById('modal-merma').style.display = 'none'; }

    function abrirResurtir(id, nombre, unidad) {
      document.getElementById('resurtir-id').value = id;
      document.getElementById('resurtir-subtitulo').textContent = `¿Cuántos ${unidad} de "${nombre}" acaban de llegar?`;
      const inputCant = document.getElementById('resurtir-cantidad');
      inputCant.value = '';
      document.getElementById('modal-resurtir').style.display = 'flex';
      setTimeout(() => inputCant.focus(), 100);
    }

        function cerrarResurtir() {
      document.getElementById('modal-resurtir').style.display = 'none';
      document.getElementById('modal-modificar').style.display = 'flex';
    }

    function guardarVolverModificar() {
      const idInsumo = document.getElementById('resurtir-id').value;
      if (idInsumo) {
        sessionStorage.setItem('reabrir_modificar_id', idInsumo);
      }
    }



    function abrirKardex() { document.getElementById('modal-kardex').style.display = 'flex'; }
    function cerrarKardex() { document.getElementById('modal-kardex').style.display = 'none'; }
    function cerrarAlertasInicio() { document.getElementById('modal-alertas-inicio').style.display = 'none'; }

    function exportarExcel() {
      let csv = [];
      const rows = document.querySelectorAll('#tabla-exportar tr');
      for (let i = 0; i < rows.length; i++) {
        if (rows.item(i).style.display === 'none' || rows.item(i).id === 'sin-resultados') continue;
        let row = [], cols = rows.item(i).querySelectorAll('td, th');
        for (let j = 0; j < cols.length - 1; j++) {
          let data = cols.item(j).innerText.replace(/(\r\n|\n|\r)/gm, ' ').trim();
          row.push('"' + data + '"');
        }
        csv.push(row.join(','));
      }
      const csvFile = new Blob(["\uFEFF" + csv.join('\n')], { type: 'text/csv;charset=utf-8;' });
      const link = document.createElement('a');
      link.download = 'inventario_insumos.csv';
      link.href = URL.createObjectURL(csvFile);
      link.click();
    }

    function exportarKardex() {
      const items = document.querySelectorAll('#modal-kardex .papel-bitacora div');
      if (items.length === 0) return alert('No hay movimientos para exportar.');
      let csv = ['"Fecha y Detalle del Movimiento"'];
      items.forEach(el => csv.push('"' + el.innerText.replace(/"/g, '""') + '"'));
      const blob = new Blob(["\uFEFF" + csv.join('\n')], { type: 'text/csv;charset=utf-8;' });
      const a = document.createElement('a');
      a.download = 'bitacora_kardex.csv';
      a.href = URL.createObjectURL(blob);
      a.click();
    }

    document.querySelectorAll('.modal-form, form').forEach(f => {
      f.addEventListener('submit', () => {
        const tabActiva = document.querySelector('.tab-btn.activa');
        if (tabActiva) {
          sessionStorage.setItem('categoria_activa', tabActiva.innerText.trim());
        }
      });
    });

    window.addEventListener('DOMContentLoaded', () => {
      ponerTemaTabla('tema-todos');
      aplicarFiltros(true);

      const bCompras = document.getElementById('banner-compras');
      const bCaducar = document.getElementById('banner-caducar');
      const modalAlertas = document.getElementById('modal-alertas-inicio');
      if (modalAlertas && ((bCompras && bCompras.style.display !== 'none') || (bCaducar && bCaducar.style.display !== 'none'))) {
        if (!sessionStorage.getItem('alertas_vistas')) {
          modalAlertas.style.display = 'flex';
          sessionStorage.setItem('alertas_vistas', '1');
        }
      }

      const catGuardada = sessionStorage.getItem('categoria_activa');
      if (catGuardada) {
        sessionStorage.removeItem('categoria_activa');
        document.querySelectorAll('.tab-btn').forEach(btn => {
          if (btn.innerText.trim() === catGuardada) btn.click();
        });
      }
    });

    (function () {
      window.history.pushState({ page: 1 }, "", window.location.href);
      window.history.pushState({ page: 2 }, "", window.location.href);
      window.addEventListener("popstate", function () { window.history.pushState({ page: 2 }, "", window.location.href); });
      window.addEventListener("pageshow", function (event) { if (event.persisted) window.location.reload(); });
    })();

    // Crear el gorro de chef que sigue el cursor
    (function () {
      const gorro = document.createElement('div');
      gorro.id = 'chef-cursor';
      gorro.innerHTML = `
        <svg viewBox="0 0 36 36" width="34" height="34" xmlns="http://w3.org">
          <path d="M10 21 C6 21, 5 15, 9 13 C8 8, 13 5, 18 7 C23 5, 28 8, 27 13 C31 15, 30 21, 26 21 Z"
                fill="#ffffff" stroke="#4a2e1b" stroke-width="2" stroke-linejoin="round"/>
          <rect x="10" y="21" width="16" height="7" rx="1.5"
                fill="#f7e3c6" stroke="#4a2e1b" stroke-width="2"/>
          <line x1="14" y1="13" x2="14" y2="19" stroke="#8c5a3c" stroke-width="1.5" stroke-linecap="round"/>
          <line x1="18" y1="12" x2="18" y2="19" stroke="#8c5a3c" stroke-width="1.5" stroke-linecap="round"/>
          <line x1="22" y1="13" x2="22" y2="19" stroke="#8c5a3c" stroke-width="1.5" stroke-linecap="round"/>
        </svg>
      `;
      document.body.appendChild(gorro);

      window.addEventListener('mousemove', (e) => {
        gorro.style.left = e.clientX + 'px';
        gorro.style.top = e.clientY + 'px';
      });

      window.addEventListener('mousedown', () => gorro.classList.add('clic'));
      window.addEventListener('mouseup', () => gorro.classList.remove('clic'));
    })();
    const listaSugerencias = document.getElementById('sugerenciasLista');

// Extraemos todos los nombres de los insumos de tu tabla
const insumosDisponibles = Array.from(filasTabla).map(fila => {
  return fila.querySelector('td').innerText.split('\n')[0].trim();
});

inputBuscador.addEventListener('input', function () {
  const textoOriginal = this.value.trim();
  const busqueda = normalizarTexto(textoOriginal);
  
  listaSugerencias.innerHTML = '';

  // 1. Filtrar la tabla por letra inicial
  filasTabla.forEach(fila => {
    const nombreInsumo = normalizarTexto(fila.querySelector('td').innerText.split('\n')[0]);
    fila.style.display = nombreInsumo.startsWith(busqueda) ? '' : 'none';
  });

  // 2. Mostrar sugerencias estilo YouTube si hay texto escrito
  if (busqueda.length === 0) {
    listaSugerencias.style.display = 'none';
    return;
  }

  const coincidencias = insumosDisponibles.filter(nombre => 
    normalizarTexto(nombre).startsWith(busqueda)
  );

  if (coincidencias.length > 0) {
    coincidencias.forEach(nombre => {
      const li = document.createElement('li');
      // Resalta en negrita lo que falta por escribir, igual que YouTube
      const parteEscrita = nombre.slice(0, textoOriginal.length);
      const parteRestante = nombre.slice(textoOriginal.length);
      
      li.innerHTML = `<span class="sug-icon">🔍</span> <span>${parteEscrita}<strong>${parteRestante}</strong></span>`;
      
      // Al hacer clic en una sugerencia, rellena el buscador y filtra solo ese producto
      li.addEventListener('click', () => {
        inputBuscador.value = nombre;
        listaSugerencias.style.display = 'none';
        inputBuscador.dispatchEvent(new Event('input'));
        listaSugerencias.style.display = 'none';
      });

      listaSugerencias.appendChild(li);
    });
    listaSugerencias.style.display = 'block';
  } else {
    listaSugerencias.style.display = 'none';
  }
});

// Cerrar el desplegable si haces clic fuera del buscador
document.addEventListener('click', (e) => {
  if (!e.target.closest('.search-wrapper')) {
    listaSugerencias.style.display = 'none';
  }
});

</script>
</body>
</html>