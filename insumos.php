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
try { $conn->query("ALTER TABLE inventario_insumos ADD COLUMN imagen VARCHAR(255) NULL"); } catch (Throwable $e) {}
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

        $prev = $conn->query("SELECT nombre, entrada, en_uso, merma, imagen FROM inventario_insumos WHERE id = $id")->fetch_assoc();
        $merma_actual = $prev ? floatval($prev['merma']) : 0;
        $max_uso = round(max(0, $entrada - $merma_actual), 2);
        $en_uso = round(min($max_uso, max(0, floatval($_POST['en_uso']))), 2);

        $nombre_imagen = $prev['imagen'] ?? null;
        if (isset($_FILES['imagen']) && $_FILES['imagen']['error'] === UPLOAD_ERR_OK) {
            $carpeta = 'img_insumos/';
            if (!is_dir($carpeta)) { mkdir($carpeta, 0777, true); }
            $ext = strtolower(pathinfo($_FILES['imagen']['name'], PATHINFO_EXTENSION));
            $permitidas = ['jpg', 'jpeg', 'png', 'webp', 'gif', 'jfif'];
            if (in_array($ext, $permitidas)) {
                $nueva_img = uniqid('insumo_') . '.' . $ext;
                if (move_uploaded_file($_FILES['imagen']['tmp_name'], $carpeta . $nueva_img)) {
                    if (!empty($nombre_imagen) && file_exists($carpeta . $nombre_imagen)) {
                        @unlink($carpeta . $nombre_imagen);
                    }
                    $nombre_imagen = $nueva_img;
                }
            }
        }

        $stmt = $conn->prepare("UPDATE inventario_insumos SET nombre=?, categoria=?, unidad=?, entrada=?, en_uso=?, minimo=?, fecha_caducidad=?, imagen=? WHERE id=?");
        $stmt->bind_param("sssdddssi", $nombre, $categoria, $unidad, $entrada, $en_uso, $minimo, $caducidad, $nombre_imagen, $id);
        
        if ($stmt->execute() && $prev) {
            $uso_antes = floatval($prev['en_uso']);
            $diferencia_uso = round($en_uso - $uso_antes, 2);

            if ($diferencia_uso > 0) {
                $detalle = "$usuario_activo agarró $diferencia_uso $unidad de '$nombre' (categoría: $categoria) para trabajar (van $en_uso $unidad usados).";
            } elseif ($diferencia_uso < 0) {
                $devuelto = abs($diferencia_uso);
                $detalle = "$usuario_activo regresó $devuelto $unidad de '$nombre' (categoría: $categoria) al almacén.";
            } else {
                $detalle = "$usuario_activo actualizó los datos de '$nombre' (categoría: $categoria).";
            }
            registrarKardex($conn, $id, 'USO / AJUSTE', $detalle);
        }
        $stmt->close();
    }

    if ($accion === 'resurtir') {
        $id = intval($_POST['id']);
        $cant_nueva = round(max(0, floatval($_POST['cantidad_resurtir'])), 2);

        $prev = $conn->query("SELECT nombre, categoria, unidad, entrada FROM inventario_insumos WHERE id = $id")->fetch_assoc();
        if ($prev && $cant_nueva > 0) {
            $nueva_entrada = round(floatval($prev['entrada']) + $cant_nueva, 2);

            $stmt = $conn->prepare("UPDATE inventario_insumos SET entrada = ? WHERE id = ?");
            $stmt->bind_param("di", $nueva_entrada, $id);
            if ($stmt->execute()) {
                $detalle = "$usuario_activo agregó $cant_nueva {$prev['unidad']} nuevos de '{$prev['nombre']}' (categoría: {$prev['categoria']}) que llegaron de compra.";
                registrarKardex($conn, $id, 'COMPRA', $detalle);
            }
            $stmt->close();
        }
    }

    if ($accion === 'sacar_uso') {
        $id = intval($_POST['id']);
        $cant_sacar = round(max(0, floatval($_POST['cantidad_sacar'])), 2);

        $prev = $conn->query("SELECT nombre, categoria, unidad, entrada, en_uso, merma FROM inventario_insumos WHERE id = $id")->fetch_assoc();
        if ($prev && $cant_sacar > 0) {
            $disp_actual = round(max(0, floatval($prev['entrada']) - floatval($prev['en_uso']) - floatval($prev['merma'])), 2);
            $sacar_aplicado = round(min($disp_actual, $cant_sacar), 2);
            
            if ($sacar_aplicado > 0) {
                $nuevo_en_uso = round(floatval($prev['en_uso']) + $sacar_aplicado, 2);

                $stmt = $conn->prepare("UPDATE inventario_insumos SET en_uso = ? WHERE id = ?");
                $stmt->bind_param("di", $nuevo_en_uso, $id);
                if ($stmt->execute()) {
                    $detalle = "$usuario_activo sacó $sacar_aplicado {$prev['unidad']} de '{$prev['nombre']}' (categoría: {$prev['categoria']}) para producción (van $nuevo_en_uso {$prev['unidad']} usados).";
                    registrarKardex($conn, $id, 'SALIDA A USO', $detalle);
                }
                $stmt->close();
            }
        }
    }

    if ($accion === 'merma') {
        $id = intval($_POST['id']);
        $cant_merma = round(max(0, floatval($_POST['cantidad_merma'])), 2);
        $motivo = trim($_POST['motivo_merma'] ?? 'Caducidad / Accidente');

        $prev = $conn->query("SELECT nombre, categoria, unidad, entrada, en_uso, merma FROM inventario_insumos WHERE id = $id")->fetch_assoc();
        if ($prev && $cant_merma > 0) {
            $disp_actual = round(max(0, floatval($prev['entrada']) - floatval($prev['en_uso']) - floatval($prev['merma'])), 2);
            $merma_aplicada = round(min($disp_actual, $cant_merma), 2);
            $nueva_merma = round(floatval($prev['merma']) + $merma_aplicada, 2);

            $stmt = $conn->prepare("UPDATE inventario_insumos SET merma = ? WHERE id = ?");
            $stmt->bind_param("di", $nueva_merma, $id);
            if ($stmt->execute()) {
                $detalle = "Se tiraron $merma_aplicada {$prev['unidad']} de '{$prev['nombre']}' (categoría: {$prev['categoria']}). Motivo: $motivo. Registró: $usuario_activo.";
                registrarKardex($conn, $id, 'MERMA', $detalle);
            }
            $stmt->close();
        }
    }

    if ($accion === 'eliminar' && $rol_usuario === 'admin') {
        $id = intval($_POST['id']);
        $prev = $conn->query("SELECT nombre, categoria FROM inventario_insumos WHERE id = $id")->fetch_assoc();

        $stmt = $conn->prepare("UPDATE inventario_insumos SET activo = 0 WHERE id = ?");
        $stmt->bind_param("i", $id);
        if ($stmt->execute() && $prev) {
            $detalle = "'{$prev['nombre']}' — estaba en la categoría: {$prev['categoria']}.";
            registrarKardex($conn, $id, 'ELIMINÓ', $detalle);
        }
        $stmt->close();
    }

    if ($accion === 'eliminar_kardex' && $rol_usuario === 'admin') {
        $id_kardex = intval($_POST['id_kardex']);
        $stmt = $conn->prepare("DELETE FROM eventos_insumos WHERE id = ?");
        $stmt->bind_param("i", $id_kardex);
        $stmt->execute();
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

$kardex_res = $conn->query("SELECT e.*, i.categoria AS cat_insumo FROM eventos_insumos e LEFT JOIN inventario_insumos i ON e.insumo_id = i.id ORDER BY e.fecha_evento DESC LIMIT 200");

?>


<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>BakeStock | Gestión de Inventario e Insumos</title>
<style>
    * { box-sizing: border-box; margin: 0; padding: 0; }
    /* 1. Fijamos la pantalla a 100vh y quitamos el scroll general en escritorio */
    html, body { height: 100vh !important; overflow: hidden !important; }
    body { background-color: #7c5e49 !important; color: #292524; font-family: system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif; display: flex !important; }

    /* PANEL LATERAL (Fijo, sin moverse) */
    .sidebar { width: 245px; height: 100vh; overflow-y: auto; background: linear-gradient(180deg, #382315 0%, #26160c 100%); color: #e7ddd5; display: flex; flex-direction: column; justify-content: space-between; padding: 1.4rem 1rem; flex-shrink: 0; border-right: 1px solid #5c3e28; box-shadow: 4px 0 20px rgba(0, 0, 0, 0.25); }
    .brand { font-size: 1.38rem; font-weight: 900; background: linear-gradient(90deg, #f5b942, #fde68a, #f59e0b); -webkit-background-clip: text; -webkit-text-fill-color: transparent; padding: 0 0.5rem 1.15rem; border-bottom: 1px solid rgba(245, 185, 66, 0.25); margin-bottom: 1.2rem; }
    .menu-grupo { margin-bottom: 1.35rem; }
    .menu-titulo { font-size: 0.7rem; font-weight: 800; text-transform: uppercase; letter-spacing: 0.1em; color: #a89382; padding: 0 0.65rem 0.5rem; }
    .menu-item { position: relative; display: block; width: 100%; text-align: left; background: transparent; border: 1px solid transparent; color: #e7ddd5; padding: 0.65rem 0.85rem; border-radius: 10px; font-size: 0.86rem; font-weight: 600; text-decoration: none; margin-bottom: 0.35rem; transition: transform 0.2s ease, background-color 0.2s ease, border-color 0.2s ease, box-shadow 0.2s ease; }
    .menu-item:hover { background-color: rgba(245, 185, 66, 0.12); border-color: rgba(245, 185, 66, 0.35); color: #ffffff; transform: translateX(5px); }
    .menu-item.activa { background: linear-gradient(90deg, rgba(217, 119, 6, 0.28) 0%, rgba(92, 58, 33, 0.65) 100%); border-color: #f59e0b; color: #fde68a; font-weight: 700; box-shadow: 0 4px 14px rgba(245, 158, 11, 0.22); transform: translateX(4px); }
    .menu-item.activa::before { content: ""; position: absolute; left: 0; top: 18%; height: 64%; width: 4px; background-color: #f5b942; border-radius: 0 4px 4px 0; box-shadow: 0 0 8px #f5b942; }
    .menu-item:active { transform: scale(0.97); }
    .sidebar-footer { border-top: 1px solid rgba(245, 185, 66, 0.2); padding-top: 0.9rem; }
    .sidebar-footer a:last-child:hover { background-color: rgba(220, 38, 38, 0.2); border-color: rgba(239, 68, 68, 0.5); color: #fca5a5; }

    /* ÁREA PRINCIPAL (Fija a la altura de la pantalla) */
    .main-area { flex: 1; padding: 1.35rem 1.75rem; display: flex; flex-direction: column; min-width: 0; height: 100vh; overflow: hidden; }
    .top-tabs { display: flex; justify-content: center; flex-wrap: wrap; gap: 0.55rem; margin-bottom: 1.1rem; flex-shrink: 0; }
    .tab-btn { background-color: #4f3320; color: #e7ddd5; border: 1px solid #6e4930; padding: 0.55rem 1.05rem; border-radius: 10px; font-size: 0.84rem; font-weight: 700; cursor: pointer; transition: all 0.18s; }
    .tab-btn:hover { background-color: #634129; }
    .tab-btn.activa { background-color: #ffffff; color: #382315; border-color: #ffffff; box-shadow: 0 4px 12px rgba(0,0,0,0.18); }

    /* TARJETAS KPI */
    .kpi-grid { display: grid; grid-template-columns: repeat(4, 1fr); gap: 0.85rem; flex-shrink: 0; }
    .kpi-card { background-color: #ffffff; border-radius: 12px; padding: 0.85rem 1.1rem; display: flex; justify-content: space-between; align-items: center; font-size: 0.78rem; font-weight: 800; color: #57534e; cursor: pointer; border: 2px solid transparent; box-shadow: 0 6px 15px rgba(43, 26, 15, 0.12); transition: transform 0.15s, border-color 0.15s; }
    .kpi-card:hover { transform: translateY(-2px); }
    .kpi-card span { background-color: #382315; color: #ffffff; padding: 0.32rem 0.68rem; border-radius: 8px; font-size: 0.92rem; }
    .kpi-card.kpi-activa { border-color: #382315; }
    .kpi-card.ok { color: #15803d; } .kpi-card.ok span { background-color: #dcfce7; color: #15803d; }
    .kpi-card.bajo { color: #b45309; } .kpi-card.bajo span { background-color: #fef3c7; color: #b45309; }
    .kpi-card.agotado { color: #b91c1c; } .kpi-card.agotado span { background-color: #fee2e2; color: #b91c1c; }

    /* BUSCADOR */
    .search-wrapper { position: relative; width: 100%; flex-shrink: 0; }
    .search-bar { width: 100%; padding: 0.78rem 1.1rem; border-radius: 12px; border: 1px solid #d6c7b2; font-size: 0.9rem; color: #292524; outline: none; }
    .search-bar:focus { border-color: #b45309; }
    .suggestions-dropdown { position: absolute; top: 100%; left: 0; right: 0; background: #ffffff; border: 1px solid #d6c7b2; border-top: none; border-radius: 0 0 12px 12px; box-shadow: 0 8px 20px rgba(59, 36, 22, 0.15); list-style: none; margin: 0; padding: 6px 0; z-index: 999; display: none; max-height: 260px; overflow-y: auto; }
    .suggestions-dropdown li { padding: 10px 16px; cursor: pointer; display: flex; align-items: center; gap: 10px; font-size: 14px; color: #2b180c; }
    .suggestions-dropdown li:hover { background-color: #f7efe2; }

    /* CONTENEDOR DE TABLA (Ajustado para contener el scroll interno) */
    .content-box { background-color: #ffffff; border-radius: 16px; padding: 1.45rem 1.65rem; box-shadow: 0 12px 28px rgba(43, 26, 15, 0.22); flex: 1; display: flex; flex-direction: column; overflow: hidden; min-height: 0; }
    .panel-header { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 0.8rem; margin-bottom: 1.1rem; flex-shrink: 0; }
    .panel-header h1 { font-size: 1.32rem; font-weight: 800; color: #2b180c; }
    .header-actions { display: flex; gap: 0.6rem; flex-wrap: wrap; }
    .btn-excel { background-color: #15803d; color: #ffffff; border: none; padding: 0.55rem 0.95rem; border-radius: 8px; font-size: 0.82rem; font-weight: 700; cursor: pointer; }
    .btn-print { background-color: #5c3a21; color: #ffffff; border: none; padding: 0.55rem 0.95rem; border-radius: 8px; font-size: 0.82rem; font-weight: 700; cursor: pointer; }
    .tabla-titulo { font-size: 0.92rem; font-weight: 700; color: #44403c; }

    /* TABLA Y FILAS (Aquí es donde ocurre el único scroll) */
    .tabla-contenedor { width: 100%; overflow-x: auto; overflow-y: auto; border-radius: 10px; border: 1px solid #e7ddd5; max-height: 100%; }
    table { width: 100%; border-collapse: collapse; font-size: 0.86rem; min-width: 720px; }
    thead th { position: sticky; top: 0; z-index: 10; background-color: #382315; color: #ffffff; text-align: left; padding: 0.78rem 0.95rem; font-size: 0.78rem; font-weight: 700; white-space: nowrap; }
    thead th.num, tbody td.num { text-align: center; }
    tbody td { padding: 0.75rem 0.95rem; border-bottom: 1px solid #efe7df; vertical-align: middle; }
    tbody tr.fila-impar { background-color: #ffffff; }
    tbody tr.fila-par { background-color: #fbf7f3; }
    tbody tr:hover { background-color: #f5ebe0; }

    .unit-tag { display: inline-block; background-color: #efe7df; color: #5c3a21; font-size: 0.7rem; font-weight: 700; padding: 0.12rem 0.45rem; border-radius: 5px; margin-left: 0.35rem; }
    .cat-sub { display: block; font-size: 0.73rem; color: #78716c; margin-top: 0.15rem; }
    .badge-estado { display: inline-block; padding: 0.25rem 0.65rem; border-radius: 6px; font-size: 0.72rem; font-weight: 800; white-space: nowrap; }
    .estado-ok { background-color: #dcfce7; color: #15803d; }
    .estado-bajo { background-color: #fef3c7; color: #b45309; }
    .estado-agotado { background-color: #fee2e2; color: #b91c1c; }

    /* BOTONES EN FILA */
    /* BOTONES EN FILA (Más grandes, con relieve y brillo al pasar el cursor) */
    .btn-row-editar { background: linear-gradient(180deg, #5c3a21 0%, #382315 100%); color: #fde68a; border: 1px solid #855834; padding: 0.52rem 0.98rem; border-radius: 9px; font-size: 0.83rem; font-weight: 800; letter-spacing: 0.02em; box-shadow: 0 3px 8px rgba(56, 35, 21, 0.25); transition: transform 0.18s ease, box-shadow 0.18s ease, border-color 0.18s ease; }
    .btn-row-editar:hover { transform: translateY(-2px); border-color: #f5b942; box-shadow: 0 6px 14px rgba(245, 185, 66, 0.35); color: #ffffff; }
    .btn-row-merma { background: linear-gradient(180deg, #ea580c 0%, #c2410c 100%); color: #ffffff; border: 1px solid #fb923c; padding: 0.52rem 0.98rem; border-radius: 9px; font-size: 0.83rem; font-weight: 800; letter-spacing: 0.02em; box-shadow: 0 3px 8px rgba(194, 65, 12, 0.28); transition: transform 0.18s ease, box-shadow 0.18s ease, filter 0.18s ease; }
    .btn-row-merma:hover { transform: translateY(-2px); filter: brightness(1.08); box-shadow: 0 6px 14px rgba(234, 88, 12, 0.45); }
    .btn-row-eliminar { background: linear-gradient(180deg, #dc2626 0%, #991b1b 100%); color: #ffffff; border: 1px solid #f87171; padding: 0.52rem 0.92rem; border-radius: 9px; font-size: 0.83rem; font-weight: 800; letter-spacing: 0.02em; box-shadow: 0 3px 8px rgba(185, 28, 28, 0.28); transition: transform 0.18s ease, box-shadow 0.18s ease, filter 0.18s ease; }
    .btn-row-eliminar:hover { transform: translateY(-2px); filter: brightness(1.08); box-shadow: 0 6px 14px rgba(220, 38, 38, 0.45); }
    .btn-row-editar:active, .btn-row-merma:active, .btn-row-eliminar:active { transform: scale(0.95); }

    /* BOTONES DE PAGINACIÓN (Anterior y Siguiente con estilo BakeStock) */
    .btn-pag { background: linear-gradient(180deg, #4f3320 0%, #2b180c 100%); color: #fde68a; border: 1px solid #855834; padding: 0.58rem 1.15rem; border-radius: 10px; font-size: 0.85rem; font-weight: 800; box-shadow: 0 4px 10px rgba(43, 24, 12, 0.25); transition: transform 0.18s ease, box-shadow 0.18s ease, border-color 0.18s ease; }
    .btn-pag:hover:not(:disabled) { transform: translateY(-2px); border-color: #f5b942; box-shadow: 0 6px 15px rgba(245, 185, 66, 0.35); color: #ffffff; }
    .btn-pag:active:not(:disabled) { transform: scale(0.96); }
    .btn-pag:disabled { background: #e7ddd5; color: #a89382; border-color: #d6c7b2; box-shadow: none; }

    /* SCROLLBAR PERSONALIZADO EN TONO BAKESTOCK */
    .tabla-contenedor::-webkit-scrollbar { width: 9px; height: 9px; }
    .tabla-contenedor::-webkit-scrollbar-track { background: #f5ebe0; border-radius: 8px; }
    .tabla-contenedor::-webkit-scrollbar-thumb { background: #855834; border-radius: 8px; border: 2px solid #f5ebe0; }
    .tabla-contenedor::-webkit-scrollbar-thumb:hover { background: #5c3a21; }

        /* VISIBILIDAD DINÁMICA SEGÚN EL BOTÓN DEL PANEL */
    #tabla-exportar.sin-acciones th.col-accion,
    #tabla-exportar.sin-acciones td.col-accion { display: none !important; }
    #tabla-exportar td.col-accion button,
    #tabla-exportar td.col-accion form { display: none; }
    #tabla-exportar.modo-editar td.col-accion .btn-row-editar,
    #tabla-exportar.modo-editar td.col-accion .btn-row-merma { display: inline-block !important; }
    #tabla-exportar.modo-merma td.col-accion .btn-row-merma { display: inline-block !important; }
    #tabla-exportar.modo-eliminar td.col-accion .btn-row-merma,
    #tabla-exportar.modo-eliminar td.col-accion form,
    #tabla-exportar.modo-eliminar td.col-accion .btn-row-eliminar { display: inline-block !important; }

    /* PAGINACIÓN Y MODALES */
    .paginacion-bar { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 0.6rem; margin-top: auto; padding-top: 1rem; flex-shrink: 0; }
    .btn-pag { background-color: #382315; color: #ffffff; border: none; padding: 0.48rem 0.9rem; border-radius: 8px; font-size: 0.8rem; font-weight: 700; cursor: pointer; }
    .btn-pag:disabled { background-color: #d6ccc2; color: #78716c; cursor: not-allowed; }
    .modal-overlay { position: fixed; inset: 0; background: rgba(28, 16, 8, 0.65); display: none; justify-content: center; align-items: center; z-index: 1000; padding: 1rem; }
    .modal-box { background: #ffffff; border-radius: 14px; width: 100%; max-width: 480px; max-height: 92vh; overflow-y: auto; padding: 1.5rem; box-shadow: 0 20px 40px rgba(0,0,0,0.3); }
    .modal-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 1rem; }
    .modal-header h2 { font-size: 1.15rem; color: #2b180c; }
    .btn-cerrar-modal { background: none; border: none; font-size: 1.3rem; cursor: pointer; color: #78716c; }
    .form-group { margin-bottom: 0.85rem; }
    .form-group label { display: block; font-size: 0.8rem; font-weight: 700; color: #44403c; margin-bottom: 0.3rem; }
    .form-group input, .form-group select { width: 100%; padding: 0.58rem 0.75rem; border: 1px solid #d6c7b2; border-radius: 8px; font-size: 0.88rem; }
    .form-row { display: grid; grid-template-columns: 1fr 1fr; gap: 0.75rem; }
    .modal-actions { display: flex; justify-content: flex-end; gap: 0.6rem; margin-top: 1.1rem; }

    /* ========================================================
       ADAPTACIÓN RESPONSIVA (TABLETS Y CELULARES)
       No afecta nada en computadora de escritorio (> 900px)
       ======================================================== */
    @media (max-width: 900px) {
      html, body { height: auto !important; min-height: 100vh !important; overflow-y: auto !important; overflow-x: hidden !important; }
      body { flex-direction: column !important; }
      .sidebar { width: 100%; height: auto; border-right: none; border-bottom: 2px solid #5c3e28; padding: 1rem; }
.menu-grupo { display: flex; flex-wrap: wrap; gap: 0.4rem; margin-bottom: 0.8rem; }
.menu-titulo { width: 100%; padding-bottom: 0.25rem; }
.menu-item { width: auto; flex: 1 1 auto; text-align: center; margin-bottom: 0; font-size: 0.8rem; padding: 0.5rem 0.65rem; }
.sidebar-footer { display: flex; gap: 0.5rem; padding-top: 0.7rem; }
.main-area { height: auto; overflow: visible; padding: 1rem; }
.kpi-grid { grid-template-columns: repeat(2, 1fr); gap: 0.65rem; }
.content-box { padding: 1.1rem; overflow: visible; min-height: 450px; }
.tabla-contenedor { max-height: 60vh; }
}
@media (max-width: 540px) {
.kpi-grid { grid-template-columns: 1fr; }
.form-row { grid-template-columns: 1fr; }
.panel-header { flex-direction: column; align-items: flex-start; }
.header-actions { width: 100%; }
.header-actions button { flex: 1; }
}
@media print {
.sidebar, .top-tabs, .kpi-grid, .search-wrapper, .header-actions, .paginacion-bar, th.col-accion, td.col-accion { display: none !important; }
html, body, .main-area, .content-box, .tabla-contenedor { background: #ffffff !important; margin: 0 !important; padding: 0 !important; width: 100% !important; height: auto !important; overflow: visible !important; box-shadow: none !important; }
#tabla-exportar tbody tr.fila-insumo { display: table-row !important; }
}
/* Cursor nativo del sistema con Gorro de Chef (Velocidad instantánea, 0% retraso) */
html, body {
    cursor: url("data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHdpZHRoPSIyOCIgaGVpZ2h0PSIyOCIgdmlld0JveD0iMCAwIDMyIDMyIj48cGF0aCBkPSJNOSAyMWgxNHY1SDl6IiBmaWxsPSIjZmZmZmZmIiBzdHJva2U9IiMzODIzMTUiIHN0cm9rZS13aWR0aD0iMiIvPjxwYXRoIGQ9Ik04IDIxYy0zIDAtNS0yLjUtNS01LjVDMyAxMi41IDUuMiAxMCA4IDEwYy41LTMuNSAzLjgtNiA4LTZzNy41IDIuNSA4IDZjMi44IDAgNSAyLjUgNSA1LjUgMCAzLTIgNS41LTUgNS41SDh6IiBmaWxsPSIjZmZmZmZmIiBzdHJva2U9IiMzODIzMTUiIHN0cm9rZS13aWR0aD0iMiIvPjxsaW5lIHgxPSIxMiIgeTE9IjE1IiB4Mj0iMTIiIHkyPSIxOSIgc3Ryb2tlPSIjZDZjN2IyIiBzdHJva2Utd2lkdGg9IjEuNSIvPjxsaW5lIHgxPSIxNiIgeTE9IjE0IiB4Mj0iMTYiIHkyPSIxOSIgc3Ryb2tlPSIjZDZjN2IyIiBzdHJva2Utd2lkdGg9IjEuNSIvPjxsaW5lIHgxPSIyMCIgeTE9IjE1IiB4Mj0iMjAiIHkyPSIxOSIgc3Ryb2tlPSIjZDZjN2IyIiBzdHJva2Utd2lkdGg9IjEuNSIvPjwvc3ZnPg==") 14 14, auto;
}

/* Manita nativa rápida para hacer clic cómodo en botones, enlaces e inputs */
button, a, select, input, .kpi-card, .tab-btn, .menu-item {
    cursor: pointer;
}
/* Gorro de chef rápido en TODA la página, sin cambiar a la manita de Windows */
* {
    cursor: url("data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHdpZHRoPSIyOCIgaGVpZ2h0PSIyOCIgdmlld0JveD0iMCAwIDMyIDMyIj48cGF0aCBkPSJNOSAyMWgxNHY1SDl6IiBmaWxsPSIjZmZmZmZmIiBzdHJva2U9IiMzODIzMTUiIHN0cm9rZS13aWR0aD0iMiIvPjxwYXRoIGQ9Ik04IDIxYy0zIDAtNS0yLjUtNS01LjVDMyAxMi41IDUuMiAxMCA4IDEwYy41LTMuNSAzLjgtNiA4LTZzNy41IDIuNSA4IDZjMi44IDAgNSAyLjUgNSA1LjUgMCAzLTIgNS41LTUgNS41SDh6IiBmaWxsPSIjZmZmZmZmIiBzdHJva2U9IiMzODIzMTUiIHN0cm9rZS13aWR0aD0iMiIvPjxsaW5lIHgxPSIxMiIgeTE9IjE1IiB4Mj0iMTIiIHkyPSIxOSIgc3Ryb2tlPSIjZDZjN2IyIiBzdHJva2Utd2lkdGg9IjEuNSIvPjxsaW5lIHgxPSIxNiIgeTE9IjE0IiB4Mj0iMTYiIHkyPSIxOSIgc3Ryb2tlPSIjZDZjN2IyIiBzdHJva2Utd2lkdGg9IjEuNSIvPjxsaW5lIHgxPSIyMCIgeTE9IjE1IiB4Mj0iMjAiIHkyPSIxOSIgc3Ryb2tlPSIjZDZjN2IyIiBzdHJva2Utd2lkdGg9IjEuNSIvPjwvc3ZnPg==") 14 14, auto !important;
}

</style>

</head>
<body>

  <aside class="sidebar">
    <div>
      <div class="brand">🥖 Panel BakeStock</div>
      <div class="menu-grupo">
      </div>
      <div class="menu-grupo">
        <div class="menu-titulo">Operación Diaria</div>
        <a href="nuevo_insumo.php" class="menu-item">+ Nuevo Insumo</a>
        <button type="button" id="btn-menu-editar" onclick="cambiarModoAccion('modo-editar', this)" class="menu-item">✏️ Modificar</button>
        <button type="button" id="btn-compras" onclick="activarVista('compras', this)" class="menu-item">🛒 Lista de Compras (<?= $stock_bajo + $sin_stock ?>)</button>
        <button type="button" id="btn-caducar" onclick="activarVista('caducar', this)" class="menu-item">⏳ Próximos a Caducar (<?= $por_caducar_total ?>)</button>
        <button type="button" id="btn-menu-mermas" onclick="cambiarModoAccion('modo-merma', this)" class="menu-item">🗑️ Mermas (<span id="badge-mermas">0</span>)</button>
        <?php if ($rol_usuario === 'admin'): ?>
          <button type="button" id="btn-menu-eliminar" onclick="cambiarModoAccion('modo-eliminar', this)" class="menu-item" style="color: #fca5a5;">❌ Eliminar</button>
        <?php endif; ?>
        <button type="button" class="menu-item" onclick="abrirKardex()">📕 Historial (Kardex)</button>
      </div>
    </div>

    <div>
      <div class="sidebar-footer">
        <a href="#" class="menu-item" onclick="window.location.replace('menu.php'); return false;">Salir a portada</a>
        <a href="#" class="menu-item" onclick="if(confirm('¿Seguro que deseas cerrar sesión?')) { sessionStorage.removeItem('aviso_ya_visto'); window.location.replace('logout.php'); } return false;">Cerrar Sesión</a>
      </div>
    </div>
  </aside>

  <main class="main-area">
    <nav class="top-tabs">
      <button type="button" id="btn-todos" class="tab-btn activa" onclick="filtrarCategoria('todas', this)">🌾 Todos los Insumos (<?= $total ?>)</button>
      <button type="button" class="tab-btn" onclick="filtrarCategoria('Secos y Harinas', this)">Secos y Harinas</button>
      <button type="button" class="tab-btn" onclick="filtrarCategoria('Lácteos y Refrigerados', this)">Lácteos y Refrigerados</button>
      <button type="button" class="tab-btn" onclick="filtrarCategoria('Rellenos y Decoración', this)">Rellenos y Decoración</button>
      <button type="button" class="tab-btn" onclick="filtrarCategoria('Empaques', this)">Empaques</button>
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
        <table id="tabla-exportar" class="sin-acciones">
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
              <td colspan="9" style="text-align: center; color: #5c3a21; background: #fbf7f3; font-weight: 700; padding: 2rem; font-size: 0.92rem;">
                <span id="mensaje-vacio-dinamico">✨ Todo en orden: no hay insumos en este apartado por el momento.</span>
              </td>
            </tr>

            <?php if (empty($insumos)) { ?>
              <tr><td colspan="9" style="text-align:center; color:#8c7a6b; padding:2.5rem;">No hay insumos registrados aún. Haz clic en <strong>"+ Nuevo Insumo"</strong> para registrar el primero.</td></tr>
            <?php } else { ?>
              <?php foreach ($insumos as $item) { 
                $disponible = $item['disponible'];
                $tieneFechaValida = (!empty($item['fecha_caducidad']) && $item['fecha_caducidad'] !== '0000-00-00');
                $caducado = $tieneFechaValida ? $item['caducado'] : false;
                $agotado = $disponible <= 0;
                $bajo = !$agotado && ($disponible <= $item['minimo']);
                $mermaVal = floatval($item['merma'] ?? 0);
                $porCaducar = (!$caducado && $tieneFechaValida && $item['fecha_caducidad'] <= $limite_caducidad);

                $estadoKey = ($caducado || $agotado) ? 'agotado' : (($bajo || $porCaducar) ? 'bajo' : 'ok');
                $necesitaCompra = ($caducado || $agotado || $bajo) ? '1' : '0';
                $unidad = htmlspecialchars($item['unidad']);
                $nombreFormateado = mb_convert_case(trim($item['nombre']), MB_CASE_TITLE, "UTF-8");
                $fechaParaEditar = $tieneFechaValida ? $item['fecha_caducidad'] : '';
                $fechaMostrar = $tieneFechaValida ? date('d/m/Y', strtotime($item['fecha_caducidad'])) : 'Sin fecha';
                $fechaReg = !empty($item['fecha_registro']) ? date('d/m/Y H:i', strtotime($item['fecha_registro'])) : '-';
              ?>
                <tr class="fila-insumo" 
                    data-nombre="<?= strtolower(htmlspecialchars($item['nombre'])) ?>" 
                    data-categoria="<?= htmlspecialchars($item['categoria']) ?>" 
                    data-estado="<?= $estadoKey ?>" 
                    data-compra="<?= $necesitaCompra ?>"
                    data-caducar="<?= $porCaducar ? '1' : '0' ?>">
                  <td>
                    <div style="display: flex; align-items: center; gap: 10px;">
                      <?php if (!empty($item['imagen']) && file_exists('img_insumos/' . $item['imagen'])): ?>
                        <img src="img_insumos/<?= htmlspecialchars($item['imagen']) ?>" alt="" style="width: 38px; height: 38px; border-radius: 6px; object-fit: cover; border: 1px solid #d6ccc2; flex-shrink: 0;">
                      <?php else: ?>
                        <div style="width: 38px; height: 38px; border-radius: 6px; background: #f5ebe0; display: flex; align-items: center; justify-content: center; font-size: 1.1rem; color: #8c7a6b; flex-shrink: 0;">📦</div>
                      <?php endif; ?>
                      <div>
                        <strong><?= htmlspecialchars($nombreFormateado) ?></strong>
                        <span class="unit-tag"><?= $unidad ?></span>
                        <span class="cat-sub"><?= htmlspecialchars($item['categoria']) ?></span>
                      </div>
                    </div>
                  </td>
                  <td class="num"><?= number_format(floatval($item['entrada']), 2) ?></td>
                  <td class="num"><strong><?= number_format($disponible, 2) ?></strong></td>
                  <td class="num"><?= number_format(floatval($item['en_uso']), 2) ?></td>
                  <td class="num" style="color: <?= $mermaVal > 0 ? '#b91c1c' : '#78716c' ?>; font-weight: <?= $mermaVal > 0 ? '700' : '400' ?>;">
                    <?= number_format($mermaVal, 2) ?>
                  </td>
                  <td class="num">
                    <?php if ($caducado): ?>
                      <span class="badge-estado estado-agotado">🚫 CADUCADO</span>
                    <?php elseif ($agotado): ?>
                      <span class="badge-estado estado-agotado">🚫 SIN STOCK</span>
                    <?php elseif ($porCaducar): ?>
                      <span class="badge-estado estado-bajo">⏳ POR CADUCAR</span>
                    <?php elseif ($bajo): ?>
                      <span class="badge-estado estado-bajo">🟡 STOCK BAJO</span>
                    <?php else: ?>
                      <span class="badge-estado estado-ok">✅ OK</span>
                    <?php endif; ?>
                  </td>
                  <td class="num" style="color: <?= ($caducado || $porCaducar) ? '#b91c1c' : '#78716c' ?>; font-weight: <?= ($caducado || $porCaducar) ? '700' : '400' ?>;">
                    <?= $fechaMostrar ?>
                  </td>
                  <td class="num" style="color: #78716c; font-size: 0.8rem;"><?= $fechaReg ?></td>
                  <td class="col-accion" style="text-align: right; white-space: nowrap;">
                    <button type="button" class="btn-row-editar" onclick="abrirModificar(<?= $item['id'] ?>, '<?= htmlspecialchars(addslashes($nombreFormateado)) ?>', '<?= htmlspecialchars(addslashes($item['categoria'])) ?>', '<?= $unidad ?>', <?= $item['entrada'] ?>, <?= $item['en_uso'] ?>, <?= $item['minimo'] ?>, '<?= $fechaParaEditar ?>')">Editar</button>
                    <button type="button" class="btn-row-merma" onclick="abrirMerma(<?= $item['id'] ?>, '<?= htmlspecialchars(addslashes($nombreFormateado)) ?>', '<?= $unidad ?>', <?= $disponible ?>)">Merma</button>
                    <?php if ($rol_usuario === 'admin'): ?>
                      <form method="POST" action="insumos.php" style="margin:0;" onsubmit="return confirm('¿Seguro que deseas eliminar <?= htmlspecialchars(addslashes($nombreFormateado)) ?>?')">
                        <input type="hidden" name="accion" value="eliminar">
                        <input type="hidden" name="id" value="<?= $item['id'] ?>">
                        <button type="submit" class="btn-row-eliminar">🗑️</button>
                      </form>
                    <?php endif; ?>
                  </td>
                </tr>
              <?php } ?>
            <?php } ?>
          </tbody>
        </table>
      </div>

      <div class="paginacion-bar">
        <span id="texto-pagina" style="font-size: 0.82rem; font-weight: 700; color: #57534e;">Página 1</span>
        <div style="display: flex; gap: 0.5rem;">
          <button type="button" id="btn-prev" class="btn-pag" onclick="cambiarPagina(-1)">← Anterior</button>
          <button type="button" id="btn-next" class="btn-pag" onclick="cambiarPagina(1)">Siguiente →</button>
        </div>
      </div>
    </div>
  </main>

  <!-- MODAL MODIFICAR INSUMO -->
  <div id="modal-modificar" class="modal-overlay">
    <div class="modal-box">
      <div class="modal-header">
        <h2>✏️ Modificar Insumo</h2>
        <button type="button" class="btn-cerrar-modal" onclick="cerrarModificar()">&times;</button>
      </div>
            <form method="POST" action="insumos.php" enctype="multipart/form-data">
        <input type="hidden" name="accion" value="modificar">
        <input type="hidden" name="id" id="mod-id">

        <div class="form-group">
          <label>Nombre del Insumo</label>
          <input type="text" name="nombre" id="mod-nombre" required>
        </div>

        <div class="form-row">
          <div class="form-group">
            <label>Categoría</label>
            <select name="categoria" id="mod-categoria" required>
              <option value="Secos y Harinas">Secos y Harinas</option>
              <option value="Lácteos y Refrigerados">Lácteos y Refrigerados</option>
              <option value="Rellenos y Decoración">Rellenos y Decoración</option>
              <option value="Empaques">Empaques</option>
            </select>
          </div>
          <div class="form-group">
            <label>Unidad</label>
            <select name="unidad" id="mod-unidad" required>
              <option value="Bultos">Bultos</option>
              <option value="bultos">bultos</option>
              <option value="kg">kg</option>
              <option value="g">g</option>
              <option value="Litros">Litros</option>
              <option value="L">L</option>
              <option value="ml">ml</option>
              <option value="Rejas">Rejas</option>
              <option value="Cubetas">Cubetas</option>
              <option value="Cajas">Cajas</option>
              <option value="cajas">cajas</option>
              <option value="Paquetes">Paquetes</option>
              <option value="Piezas">Piezas</option>
              <option value="pzas">pzas</option>
            </select>
          </div>
        </div>

        <div class="form-row">
          <div class="form-group">
            <label>Entrada Total</label>
            <input type="number" step="0.01" min="0" name="entrada" id="mod-entrada" required>
          </div>
          <div class="form-group">
            <label>En Uso (Producción)</label>
            <input type="number" step="0.01" min="0" name="en_uso" id="mod-en-uso" required>
          </div>
        </div>

        <div class="form-row">
          <div class="form-group">
            <label>Stock Mínimo (Alerta)</label>
            <input type="number" step="0.01" min="0" name="minimo" id="mod-minimo" required>
          </div>
          <div class="form-group">
            <label>Fecha de Caducidad</label>
            <input type="date" name="fecha_caducidad" id="mod-caducidad">
          </div>
        </div>

        <div class="form-group">
          <label>Cambiar o Subir Imagen (opcional)</label>
          <input type="file" name="imagen" accept="image/*">
        </div>

        <div style="display:flex; gap:0.5rem; margin-top:0.5rem;">
          <button type="button" id="btn-resurtir-modal" class="btn-excel" style="flex:1;">+ Sumar Compra</button>
          <button type="button" id="btn-sacar-modal" class="btn-row-merma" style="flex:1; padding: 0.55rem 0.95rem; font-size: 0.82rem; border-radius: 8px;">- Sacar a Producción</button>
        </div>

        <div class="modal-actions">
          <button type="button" class="btn-pag" style="background:#78716c;" onclick="cerrarModificar()">Cancelar</button>
          <button type="submit" class="btn-pag">Guardar Cambios</button>
        </div>
      </form>
    </div>
  </div>

  <!-- MODAL RESURTIR -->
  <div id="modal-resurtir" class="modal-overlay">
    <div class="modal-box" style="max-width: 400px;">
      <div class="modal-header">
        <h2>🛒 Sumar Compra</h2>
        <button type="button" class="btn-cerrar-modal" onclick="cerrarResurtir()">&times;</button>
      </div>
      <form method="POST" action="insumos.php">
        <input type="hidden" name="accion" value="resurtir">
        <input type="hidden" name="id" id="resurtir-id">
        <p style="font-size:0.88rem; margin-bottom:0.85rem; color:#44403c;">
          Insumo: <strong id="resurtir-nombre"></strong><br>
          Disponible actual: <strong id="resurtir-actual" style="color:#15803d;"></strong>
        </p>
        <div class="form-group">
          <label>Cantidad a agregar (<span id="resurtir-unidad"></span>)</label>
          <input type="number" step="0.01" min="0.01" name="cantidad_resurtir" required>
        </div>
        <div class="modal-actions">
          <button type="button" class="btn-pag" style="background:#78716c;" onclick="cerrarResurtir()">Cancelar</button>
          <button type="submit" class="btn-excel">Sumar al Inventario</button>
        </div>
      </form>
    </div>
  </div>

  <!-- MODAL SACAR A PRODUCCIÓN -->
  <div id="modal-sacar" class="modal-overlay">
    <div class="modal-box" style="max-width: 400px;">
      <div class="modal-header">
        <h2>🥖 Sacar a Producción</h2>
        <button type="button" class="btn-cerrar-modal" onclick="cerrarSacar()">&times;</button>
      </div>
      <form method="POST" action="insumos.php">
        <input type="hidden" name="accion" value="sacar_uso">
        <input type="hidden" name="id" id="sacar-id">
        <p style="font-size:0.88rem; margin-bottom:0.85rem; color:#44403c;">
          Insumo: <strong id="sacar-nombre"></strong><br>
          Disponible en almacén: <strong id="sacar-disponible" style="color:#15803d;"></strong>
        </p>
        <div class="form-group">
          <label>Cantidad a sacar (<span id="sacar-unidad"></span>)</label>
          <input type="number" step="0.01" min="0.01" name="cantidad_sacar" id="sacar-input" required>
        </div>
        <div class="modal-actions">
          <button type="button" class="btn-pag" style="background:#78716c;" onclick="cerrarSacar()">Cancelar</button>
          <button type="submit" class="btn-row-merma" style="padding: 0.55rem 0.95rem; font-size: 0.82rem; border-radius: 8px;">Confirmar Salida</button>
        </div>
      </form>
    </div>
  </div>

  <!-- MODAL MERMA -->
  <div id="modal-merma" class="modal-overlay">
    <div class="modal-box" style="max-width: 420px;">
      <div class="modal-header">
        <h2>🗑️ Registrar Merma</h2>
        <button type="button" class="btn-cerrar-modal" onclick="cerrarMerma()">&times;</button>
      </div>
      <form method="POST" action="insumos.php">
        <input type="hidden" name="accion" value="merma">
        <input type="hidden" name="id" id="merma-id">
        <p style="font-size:0.88rem; margin-bottom:0.85rem; color:#44403c;">
          Insumo: <strong id="merma-nombre"></strong> (Disponible: <span id="merma-disp"></span> <span id="merma-unidad"></span>)
        </p>
        <div class="form-group">
          <label>Cantidad perdida / mermada</label>
          <input type="number" step="0.01" min="0.01" name="cantidad_merma" id="merma-cantidad" required>
        </div>
        <div class="form-group">
          <label>Motivo de la merma</label>
          <input type="text" name="motivo_merma" placeholder="Ej. Caducidad, derrame, empaque roto..." required>
        </div>
        <div class="modal-actions">
          <button type="button" class="btn-pag" style="background:#78716c;" onclick="cerrarMerma()">Cancelar</button>
          <button type="submit" class="btn-row-merma" style="padding:0.55rem 1rem;">Registrar Merma</button>
        </div>
      </form>
    </div>
  </div>
  <!-- MODAL HISTORIAL (KARDEX) CON SEPARADOR CENTRADO DE FECHA Y HORA -->
  <div id="modal-kardex" class="modal-overlay">
    <div class="modal-box" style="max-width: 820px; width: 95%; padding: 0; overflow: hidden; border-radius: 16px; border: 1px solid #d6c7b2; display: flex; flex-direction: column; max-height: 85vh;">
      <div style="background-color: #382315; color: #ffffff; padding: 1.15rem 1.5rem; display: flex; justify-content: space-between; align-items: center; border-bottom: 3px solid #f5b942; flex-shrink: 0;">
        <div style="display: flex; align-items: center; gap: 0.65rem;">
          <span style="font-size: 1.3rem;">📋</span>
          <div>
            <h2 style="font-size: 1.12rem; color: #f5b942; margin: 0; font-weight: 800;">Historial de Movimientos (Kardex)</h2>
            <p style="font-size: 0.75rem; color: #e7ddd5; margin: 0;">Últimos registros de actividad en almacén</p>
          </div>
        </div>
        <button type="button" onclick="document.getElementById('modal-kardex').style.display='none'" style="background: rgba(255,255,255,0.12); border: none; color: #ffffff; width: 30px; height: 30px; border-radius: 8px; font-size: 1.2rem; font-weight: bold;">&times;</button>
      </div>

      <div style="padding: 1.25rem 1.5rem; overflow-y: auto; flex: 1; background-color: #ffffff;">
        <?php if ($kardex_res && $kardex_res->num_rows > 0): 
          $separador_actual = '';
          $ayer_fecha = date('Y-m-d', strtotime('-1 day'));
        ?>
          <div style="border: 1px solid #e7ddd5; border-radius: 12px; overflow: hidden;">
            <table style="width: 100%; border-collapse: collapse; font-size: 0.85rem;">
              <thead>
                <tr style="background-color: #382315; color: #ffffff;">
                  <th style="padding: 0.8rem 1rem; text-align: center; font-weight: 800; width: 145px;">Movimiento</th>
                  <th style="padding: 0.8rem 1rem; text-align: left; font-weight: 800;">Detalle de la Acción</th>
                  <?php if ($rol_usuario === 'admin'): ?>
                    <th style="padding: 0.8rem 1rem; text-align: center; font-weight: 800; width: 110px;">Acción</th>
                  <?php endif; ?>
                </tr>
              </thead>
              <tbody>
                <?php while ($ev = $kardex_res->fetch_assoc()): 
                  $tipo = strtoupper($ev['tipo_evento']);
                  $timestamp = strtotime($ev['fecha_evento']);
                  $fecha_ev = date('Y-m-d', $timestamp);
                  $fecha_hora_formateada = date('d/m/Y — H:i', $timestamp);
                  
                  if ($fecha_ev === $hoy) {
                      $titulo_separador = "HOY ($fecha_hora_formateada)";
                  } elseif ($fecha_ev === $ayer_fecha) {
                      $titulo_separador = "AYER ($fecha_hora_formateada)";
                  } else {
                      $titulo_separador = $fecha_hora_formateada;
                  }

                  if ($titulo_separador !== $separador_actual):
                      $separador_actual = $titulo_separador;
                ?>
                  <tr style="background-color: #f5ebe0; border-top: 1px solid #d6c7b2; border-bottom: 1px solid #d6c7b2;">
                    <td colspan="<?= ($rol_usuario === 'admin') ? 3 : 2 ?>" style="padding: 0.55rem 1rem; text-align: center; font-weight: 800; font-size: 0.82rem; color: #382315; letter-spacing: 0.04em;">
                      <?= $titulo_separador ?>
                    </td>
                  </tr>
                <?php endif; 

                  $bg_badge = '#efe7df'; $color_badge = '#5c3a21';
                  if (strpos($tipo, 'COMPRA') !== false || strpos($tipo, 'ALTA') !== false) {
                      $bg_badge = '#dcfce7'; $color_badge = '#15803d';
                  } elseif (strpos($tipo, 'MERMA') !== false) {
                      $bg_badge = '#ffedd5'; $color_badge = '#c2410c';
                  } elseif (strpos($tipo, 'ELIMIN') !== false || strpos($tipo, 'BAJA') !== false) {
                      $bg_badge = '#fee2e2'; $color_badge = '#b91c1c';
                  } elseif (strpos($tipo, 'USO') !== false || strpos($tipo, 'MODIFICA') !== false) {
                      $bg_badge = '#fef3c7'; $color_badge = '#b45309';
                  }

                  $texto_badge = ($tipo === 'ELIMINADO') ? 'ELIMINÓ' : $tipo;
                  $detalle_limpio = preg_replace('/^' . preg_quote($usuario_activo, '/') . '\s+quitó\s+/i', '', $ev['detalle']);
                  $cat_extra = (!empty($ev['cat_insumo']) && strpos($detalle_limpio, $ev['cat_insumo']) === false) 
                               ? " (" . $ev['cat_insumo'] . ")" 
                               : "";
                ?>
                  <tr style="border-bottom: 1px solid #f3ece4;">
                    <td style="padding: 0.85rem 1rem; text-align: center;">
                      <span style="display: inline-block; background-color: <?= $bg_badge ?>; color: <?= $color_badge ?>; padding: 0.28rem 0.65rem; border-radius: 6px; font-size: 0.72rem; font-weight: 800;">
                        <?= htmlspecialchars($texto_badge) ?>
                      </span>
                    </td>
                    <td style="padding: 0.85rem 1rem; color: #292524; line-height: 1.4;">
                      <?= htmlspecialchars($detalle_limpio . $cat_extra) ?>
                    </td>
                    <?php if ($rol_usuario === 'admin'): ?>
                      <td style="padding: 0.85rem 1rem; text-align: center;">
                        <form method="POST" action="insumos.php" onsubmit="return confirm('¿Borrar este registro del historial?');" style="margin: 0;">
                          <input type="hidden" name="accion" value="eliminar_kardex">
                          <input type="hidden" name="id_kardex" value="<?= $ev['id'] ?>">
                          <button type="submit" style="background-color: #b91c1c; color: #ffffff; border: none; padding: 0.38rem 0.75rem; border-radius: 6px; font-size: 0.76rem; font-weight: 700;">
                            Eliminar
                          </button>
                        </form>
                      </td>
                    <?php endif; ?>
                  </tr>
                <?php endwhile; ?>
              </tbody>
            </table>
          </div>
        <?php else: ?>
          <div style="padding: 2rem; text-align: center; color: #78716c;">
            Aún no hay movimientos registrados en el historial.
          </div>
        <?php endif; ?>
      </div>

      <div style="padding: 0.9rem 1.5rem; background-color: #fbf7f3; border-top: 1px solid #e7ddd5; display: flex; justify-content: flex-end; flex-shrink: 0;">
        <button type="button" onclick="document.getElementById('modal-kardex').style.display='none'" style="background-color: #382315; color: #ffffff; border: none; padding: 0.55rem 1.35rem; border-radius: 8px; font-size: 0.85rem; font-weight: 700;">
          Cerrar
        </button>
      </div>
    </div>
  </div>

  <!-- MODAL DE AVISO AUTOMÁTICO AL ENTRAR -->
  <div id="modal-alerta-inicio" class="modal-overlay">
    <div class="modal-box" style="max-width: 440px; text-align: center;">
      <div class="modal-header" style="justify-content: center; border-bottom: 1px solid #efe7df; padding-bottom: 0.75rem; margin-bottom: 1rem;">
        <h2 style="color: #b45309;">⚠️ Atención en Inventario</h2>
      </div>
      <p style="font-size: 0.92rem; color: #44403c; margin-bottom: 1rem;">
        Tienes productos que requieren revisión inmediata en la panadería:
      </p>
      <div id="lista-alertas-inicio" style="text-align: left; background: #fbf7f3; padding: 0.9rem; border-radius: 10px; border: 1px solid #e7ddd5; margin-bottom: 1.2rem; font-size: 0.88rem;">
      </div>
      <div class="modal-actions" style="justify-content: center;">
        <button type="button" class="btn-pag" onclick="cerrarAlertaInicio()">Entendido, revisar ahora</button>
      </div>
    </div>
  </div>

  <!-- AVISO AUTOMATICO AL ENTRAR -->
  <div id="aviso-bake-real" style="position: fixed; inset: 0; background: rgba(28, 16, 8, 0.72); backdrop-filter: blur(3px); z-index: 99999; display: none; justify-content: center; align-items: center; padding: 1rem; font-family: system-ui, sans-serif;">
    <div style="width: 100%; max-width: 430px; background: #2b180c; color: #ffffff; border-radius: 16px; border: 2px solid #f5b942; box-shadow: 0 25px 50px rgba(0,0,0,0.65); overflow: hidden;">
      <div style="padding: 1.35rem 1.5rem;">
        <div style="display: flex; justify-content: space-between; align-items: center; border-bottom: 1px solid #5c3e28; padding-bottom: 0.75rem; margin-bottom: 1rem;">
          <span style="font-size: 0.92rem; font-weight: 800; color: #f5b942; letter-spacing: 0.04em;">
            🔔 PENDIENTES EN PANADERÍA
          </span>
          <button type="button" onclick="document.getElementById('aviso-bake-real').style.display='none'" style="background: #4f3320; border: none; color: #ffffff; width: 28px; height: 28px; border-radius: 6px; cursor: pointer; font-weight: bold;">&times;</button>
        </div>
        <div id="contenido-aviso-real" style="display: flex; flex-direction: column; gap: 0.8rem;"></div>
        <button type="button" onclick="document.getElementById('aviso-bake-real').style.display='none'" style="width: 100%; margin-top: 1.15rem; background: #4f3320; color: #e7ddd5; border: 1px solid #6e4930; padding: 0.6rem; border-radius: 8px; font-size: 0.82rem; font-weight: 700; cursor: pointer;">
          Continuar al inventario
        </button>
      </div>
    </div>
  </div>

<script>
    let categoriaActual = 'todas';
    let vistaActual = 'todos';
    let paginaActual = 1;
    const filasPorPagina = 10;

        function cambiarModoAccion(modo, boton) {
      const tabla = document.getElementById('tabla-exportar');
      const titulo = document.getElementById('titulo-vista');
      const headerActions = document.querySelector('.header-actions');

      document.querySelectorAll('.sidebar .menu-item').forEach(b => b.classList.remove('activa'));
      if (boton) boton.classList.add('activa');

      tabla.classList.remove('sin-acciones', 'modo-editar', 'modo-merma', 'modo-eliminar');
      tabla.classList.add(modo);

      if (headerActions) headerActions.style.display = 'none';

      if (modo === 'modo-editar') {
        vistaActual = 'todos';
        if (titulo) titulo.textContent = '✏️ Modificar Insumos';
      } else if (modo === 'modo-merma') {
        vistaActual = 'mermas';
        if (titulo) titulo.textContent = '🗑️ Registro y Control de Mermas';
      } else if (modo === 'modo-eliminar') {
        vistaActual = 'todos';
        if (titulo) titulo.textContent = '❌ Eliminar Insumos del Inventario';
      }

      aplicarFiltros(true);
    }


        function activarVista(vista, boton) {
      vistaActual = vista;
      const tabla = document.getElementById('tabla-exportar');
      const titulo = document.getElementById('titulo-vista');
      const headerActions = document.querySelector('.header-actions');

      document.querySelectorAll('.sidebar .menu-item').forEach(b => b.classList.remove('activa'));
      if (boton) boton.classList.add('activa');

      tabla.classList.remove('sin-acciones', 'modo-editar', 'modo-merma', 'modo-eliminar');

      if (vista === 'compras') {
        tabla.classList.add('modo-merma');
        if (titulo) titulo.textContent = '🛒 Lista de Compras (Stock Bajo, Sin Stock o Caducado)';
        if (headerActions) headerActions.style.display = 'none';
      } else if (vista === 'caducar') {
        tabla.classList.add('modo-merma');
        if (titulo) titulo.textContent = '⏳ Insumos Próximos a Caducar (7 días)';
        if (headerActions) headerActions.style.display = 'none';
      } else {
        tabla.classList.add('sin-acciones');
        if (titulo) titulo.textContent = 'Control de Insumos';
        if (headerActions) headerActions.style.display = 'flex';
      }

      aplicarFiltros(true);
    }


    function filtrarCategoria(cat, boton) {
      categoriaActual = cat;
      document.querySelectorAll('.top-tabs .tab-btn').forEach(b => b.classList.remove('activa'));
      if (boton) boton.classList.add('activa');
      aplicarFiltros(true);
    }

    function filtrarEstadoKPI(estado, tarjeta) {
      vistaActual = estado;
      const tabla = document.getElementById('tabla-exportar');
      const titulo = document.getElementById('titulo-vista');
      const headerActions = document.querySelector('.header-actions');

      document.querySelectorAll('.kpi-card').forEach(c => c.classList.remove('kpi-activa'));
      if (tarjeta) tarjeta.classList.add('kpi-activa');

      document.querySelectorAll('.sidebar .menu-item').forEach(b => b.classList.remove('activa'));
      const btnMov = document.getElementById('btn-movimientos');
      if (btnMov) btnMov.classList.add('activa');

      if (tabla) {
        tabla.classList.remove('modo-editar', 'modo-merma', 'modo-eliminar');
        tabla.classList.add('sin-acciones');
      }
      if (titulo) titulo.textContent = 'Control de Insumos';
      if (headerActions) headerActions.style.display = 'flex';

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
      let filasCoincidentes = [];

      filas.forEach(fila => {
        const nombreNorm = fila.dataset.nombre.normalize("NFD").replace(/[\u0300-\u036f]/g, "");
        const coincideTexto = nombreNorm.startsWith(texto);
        const coincideCat = (categoriaActual === 'todas') || (fila.dataset.categoria === categoriaActual);
        const celdas = fila.querySelectorAll('td');
        const tieneMerma = parseFloat(celdas.item(4).innerText) > 0;

        if (tieneMerma) contMermas++;

        if (coincideCat) {
          contTotal++;
          if (fila.dataset.estado === 'agotado') contAgotado++;
          else if (fila.dataset.estado === 'bajo') contBajo++;
          else contOk++;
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
      if (infoPaginacion) infoPaginacion.textContent = `Mostrando ${visiblesEnPagina} de ${filasCoincidentes.length}`;

      const textoPagina = document.getElementById('texto-pagina');
      if (textoPagina) textoPagina.textContent = `Página ${paginaActual} de ${totalPaginas} (${filasCoincidentes.length} registros)`;

      const btnPrev = document.getElementById('btn-prev');
      if (btnPrev) btnPrev.disabled = (paginaActual <= 1);

      const btnNext = document.getElementById('btn-next');
      if (btnNext) btnNext.disabled = (paginaActual >= totalPaginas);

            const filaSinResultados = document.getElementById('sin-resultados');
      if (filaSinResultados) {
        if (filas.length > 0 && filasCoincidentes.length === 0) {
          const msgVacio = document.getElementById('mensaje-vacio-dinamico');
          const textoEscrito = inputBuscador ? inputBuscador.value.trim() : '';
          
          if (msgVacio) {
            if (textoEscrito !== '') {
              msgVacio.textContent = `🔍 No encontramos ningún insumo con el nombre "${textoEscrito}".`;
            } else {
              msgVacio.textContent = '✨no hay insumos en este apartado por el momento.';
            }
          }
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
      document.getElementById('mod-caducidad').value = caducidad;

      let disponible = parseFloat((entrada - enUso).toFixed(2));
      if (typeof event !== 'undefined' && event && event.target) {
        const filaActual = event.target.closest('tr');
        if (filaActual && filaActual.cells && filaActual.cells.item(2)) {
          disponible = parseFloat(filaActual.cells.item(2).textContent.trim()) || 0;
        }
      }

      const btnResurtirModal = document.getElementById('btn-resurtir-modal');
      if (btnResurtirModal) {
        btnResurtirModal.onclick = function() {
          cerrarModificar();
          abrirResurtir(id, nombre, unidad, disponible);
        };
      }

      const btnSacarModal = document.getElementById('btn-sacar-modal');
      if (btnSacarModal) {
        btnSacarModal.onclick = function() {
          cerrarModificar();
          abrirSacar(id, nombre, unidad, disponible);
        };
      }
    }
    function cerrarModificar() { document.getElementById('modal-modificar').style.display = 'none'; }

    function abrirResurtir(id, nombre, unidad, disponible) {
      document.getElementById('modal-resurtir').style.display = 'flex';
      document.getElementById('resurtir-id').value = id;
      document.getElementById('resurtir-nombre').textContent = nombre;
      document.getElementById('resurtir-unidad').textContent = unidad;
      if (document.getElementById('resurtir-actual')) {
        document.getElementById('resurtir-actual').textContent = disponible + ' ' + unidad;
      }
    }
    function cerrarResurtir() { document.getElementById('modal-resurtir').style.display = 'none'; }

    function abrirSacar(id, nombre, unidad, disponible) {
      document.getElementById('modal-sacar').style.display = 'flex';
      document.getElementById('sacar-id').value = id;
      document.getElementById('sacar-nombre').textContent = nombre;
      document.getElementById('sacar-unidad').textContent = unidad;
      if (document.getElementById('sacar-disponible')) {
        document.getElementById('sacar-disponible').textContent = disponible + ' ' + unidad;
      }
      if (document.getElementById('sacar-input')) {
        document.getElementById('sacar-input').max = disponible;
      }
    }
    function cerrarSacar() { document.getElementById('modal-sacar').style.display = 'none'; }

    function abrirMerma(id, nombre, unidad, disponible) {
      document.getElementById('modal-merma').style.display = 'flex';
      document.getElementById('merma-id').value = id;
      document.getElementById('merma-nombre').textContent = nombre;
      document.getElementById('merma-unidad').textContent = unidad;
      document.getElementById('merma-disp').textContent = disponible;
      const inpCant = document.getElementById('merma-cantidad');
      if (inpCant) inpCant.max = disponible;
    }
    function cerrarMerma() { document.getElementById('modal-merma').style.display = 'none'; }

    
    function abrirKardex() { document.getElementById('modal-kardex').style.display = 'flex'; }
    function cerrarKardex() { document.getElementById('modal-kardex').style.display = 'none'; }
    function filtrarKardexPorFecha() {
      const fechaSel = document.getElementById('filtro-fecha-kardex').value;
      const filas = document.querySelectorAll('.fila-kardex');
      filas.forEach(fila => {
        if (!fechaSel || fila.dataset.fecha === fechaSel) {
          fila.style.display = '';
        } else {
          fila.style.display = 'none';
        }
      });
    }

    function limpiarFiltroKardex() {
      document.getElementById('filtro-fecha-kardex').value = '';
      filtrarKardexPorFecha();
    }


    function exportarExcel() {
      const tabla = document.getElementById('tabla-exportar');
      const html = tabla.outerHTML;
      const url = 'data:application/vnd.ms-excel,' + encodeURIComponent(html);
      const a = document.createElement('a');
      a.href = url;
      a.download = 'Inventario_BakeStock.xls';
      a.click();
    }

            document.addEventListener('DOMContentLoaded', function() {
      aplicarFiltros(true);

      // Solo muestra el aviso cuando entras desde menu.php
      if (!document.referrer.includes('menu.php')) {
        return;
      }

      const elementosMenu = Array.from(document.querySelectorAll('.sidebar a, .sidebar button'));
      const itemCompras = elementosMenu.find(el => el.textContent.includes('Lista de Compras'));
      const itemCaducar = elementosMenu.find(el => el.textContent.includes('Próximos a Caducar'));

      const matchCompras = itemCompras ? itemCompras.textContent.match(/\d+/) : null;
      const matchCaducar = itemCaducar ? itemCaducar.textContent.match(/\d+/) : null;
      const cantCompras = matchCompras ? parseInt(matchCompras.at(0)) : 0;
      const cantCaducar = matchCaducar ? parseInt(matchCaducar.at(0)) : 0;

      if (cantCompras > 0 || cantCaducar > 0) {
        const contenedor = document.getElementById('contenido-aviso-real');
        if (contenedor) {
          contenedor.innerHTML = '';

          if (cantCompras > 0 && itemCompras) {
            const divC = document.createElement('div');
            divC.style.cssText = "background: #382315; border-left: 4px solid #ef4444; padding: 0.75rem 0.9rem; border-radius: 8px; display: flex; justify-content: space-between; align-items: center;";
            divC.innerHTML = `<div><div style="font-weight: 700; color: #fca5a5; font-size: 0.9rem;">🛒 Comprar (${cantCompras} insumos)</div><div style="font-size: 0.76rem; color: #d6c7b2;">Stock bajo o agotado</div></div><button type="button" id="btn-ir-compras" style="background: #dc2626; color: #fff; border: none; padding: 0.45rem 0.85rem; border-radius: 6px; font-size: 0.8rem; font-weight: 700; cursor: pointer;">Revisar</button>`;
            contenedor.appendChild(divC);
            divC.querySelector('#btn-ir-compras').onclick = function() {
              document.getElementById('aviso-bake-real').style.display = 'none';
              itemCompras.click();
            };
          }

          if (cantCaducar > 0 && itemCaducar) {
            const divCad = document.createElement('div');
            divCad.style.cssText = "background: #382315; border-left: 4px solid #f59e0b; padding: 0.75rem 0.9rem; border-radius: 8px; display: flex; justify-content: space-between; align-items: center;";
            divCad.innerHTML = `<div><div style="font-weight: 700; color: #fcd34d; font-size: 0.9rem;">⏳ Por caducar (${cantCaducar} insumos)</div><div style="font-size: 0.76rem; color: #d6c7b2;">Revisar fechas pronto</div></div><button type="button" id="btn-ir-caducar" style="background: #d97706; color: #fff; border: none; padding: 0.45rem 0.85rem; border-radius: 6px; font-size: 0.8rem; font-weight: 700; cursor: pointer;">Revisar</button>`;
            contenedor.appendChild(divCad);
            divCad.querySelector('#btn-ir-caducar').onclick = function() {
              document.getElementById('aviso-bake-real').style.display = 'none';
              itemCaducar.click();
            };
          }

          const modalAviso = document.getElementById('aviso-bake-real');
          if (modalAviso) {
            modalAviso.style.display = 'flex';
          }
        }
      }
    });


    window.addEventListener("pageshow", function(event) {
      const nav = performance.getEntriesByType("navigation").at(0);
      if (event.persisted || (nav && nav.type === "back_forward")) {
        window.location.reload();
      }
    });
    // 6. Gorro de chef que sigue el cursor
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
  </script>
</body>
</html>