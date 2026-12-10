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
                $detalle = "Sumar compra de +$cant_nueva {$prev['unidad']} en '{$prev['nombre']}' ($usuario_activo). Entrada: {$prev['entrada']} -> $nueva_entrada {$prev['unidad']}";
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

$kardex_res = $conn->query("SELECT * FROM eventos_insumos ORDER BY fecha_evento DESC LIMIT 50");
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

    /* PANEL LATERAL */
    .sidebar { width: 245px; min-height: 100vh; background-color: #382315; color: #e7ddd5; display: flex; flex-direction: column; justify-content: space-between; padding: 1.4rem 1rem; flex-shrink: 0; border-right: 1px solid #5c3e28; }
    .brand { font-size: 1.35rem; font-weight: 800; color: #f5b942; padding: 0 0.5rem 1.15rem; border-bottom: 1px solid #5c3e28; margin-bottom: 1.2rem; }
    .menu-grupo { margin-bottom: 1.35rem; }
    .menu-titulo { font-size: 0.7rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.08em; color: #a89382; padding: 0 0.65rem 0.45rem; }
    .menu-item { display: block; width: 100%; text-align: left; background: transparent; border: 1px solid transparent; color: #e7ddd5; padding: 0.62rem 0.75rem; border-radius: 8px; font-size: 0.86rem; font-weight: 600; text-decoration: none; cursor: pointer; margin-bottom: 0.3rem; transition: all 0.18s ease; }
    .menu-item:hover { background-color: #4f3320; color: #ffffff; }
    .menu-item.activa { background-color: #5c3a21; border-color: #d97706; color: #fcd34d; }
    .sidebar-footer { border-top: 1px solid #5c3e28; padding-top: 0.9rem; }

    /* ÁREA PRINCIPAL */
    .main-area { flex: 1; padding: 1.35rem 1.75rem; display: flex; flex-direction: column; min-width: 0; }
    .top-tabs { display: flex; justify-content: center; flex-wrap: wrap; gap: 0.55rem; margin-bottom: 1.1rem; }
    .tab-btn { background-color: #4f3320; color: #e7ddd5; border: 1px solid #6e4930; padding: 0.55rem 1.05rem; border-radius: 10px; font-size: 0.84rem; font-weight: 700; cursor: pointer; transition: all 0.18s; }
    .tab-btn:hover { background-color: #634129; }
    .tab-btn.activa { background-color: #ffffff; color: #382315; border-color: #ffffff; box-shadow: 0 4px 12px rgba(0,0,0,0.18); }

    /* TARJETAS KPI */
    .kpi-grid { display: grid; grid-template-columns: repeat(4, 1fr); gap: 0.85rem; }
    .kpi-card { background-color: #ffffff; border-radius: 12px; padding: 0.85rem 1.1rem; display: flex; justify-content: space-between; align-items: center; font-size: 0.78rem; font-weight: 800; color: #57534e; cursor: pointer; border: 2px solid transparent; box-shadow: 0 6px 15px rgba(43, 26, 15, 0.12); transition: transform 0.15s, border-color 0.15s; }
    .kpi-card:hover { transform: translateY(-2px); }
    .kpi-card span { background-color: #382315; color: #ffffff; padding: 0.32rem 0.68rem; border-radius: 8px; font-size: 0.92rem; }
    .kpi-card.kpi-activa { border-color: #382315; }
    .kpi-card.ok { color: #15803d; } .kpi-card.ok span { background-color: #dcfce7; color: #15803d; }
    .kpi-card.bajo { color: #b45309; } .kpi-card.bajo span { background-color: #fef3c7; color: #b45309; }
    .kpi-card.agotado { color: #b91c1c; } .kpi-card.agotado span { background-color: #fee2e2; color: #b91c1c; }

    /* BUSCADOR */
    .search-wrapper { position: relative; width: 100%; }
    .search-bar { padding: 0.78rem 1.1rem; border-radius: 12px; border: 1px solid #d6c7b2; font-size: 0.9rem; color: #292524; outline: none; }
    .search-bar:focus { border-color: #b45309; }
    .suggestions-dropdown { position: absolute; top: 100%; left: 0; right: 0; background: #ffffff; border: 1px solid #d6c7b2; border-top: none; border-radius: 0 0 12px 12px; box-shadow: 0 8px 20px rgba(59, 36, 22, 0.15); list-style: none; margin: 0; padding: 6px 0; z-index: 999; display: none; max-height: 260px; overflow-y: auto; }
    .suggestions-dropdown li { padding: 10px 16px; cursor: pointer; display: flex; align-items: center; gap: 10px; font-size: 14px; color: #2b180c; }
    .suggestions-dropdown li:hover { background-color: #f7efe2; }

    /* CONTENEDOR DE TABLA */
    .content-box { background-color: #ffffff; border-radius: 16px; padding: 1.45rem 1.65rem; box-shadow: 0 12px 28px rgba(43, 26, 15, 0.22); flex: 1; display: flex; flex-direction: column; }
    .panel-header { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 0.8rem; margin-bottom: 1.1rem; }
    .panel-header h1 { font-size: 1.32rem; font-weight: 800; color: #2b180c; }
    .header-actions { display: flex; gap: 0.6rem; }
    .btn-excel { background-color: #15803d; color: #ffffff; border: none; padding: 0.55rem 0.95rem; border-radius: 8px; font-size: 0.82rem; font-weight: 700; cursor: pointer; }
    .btn-print { background-color: #5c3a21; color: #ffffff; border: none; padding: 0.55rem 0.95rem; border-radius: 8px; font-size: 0.82rem; font-weight: 700; cursor: pointer; }
    .tabla-titulo { font-size: 0.92rem; font-weight: 700; color: #44403c; }

    /* TABLA Y FILAS */
    .tabla-contenedor { width: 100%; overflow-x: auto; border-radius: 10px; border: 1px solid #e7ddd5; }
    table { width: 100%; border-collapse: collapse; font-size: 0.86rem; }
    thead th { background-color: #382315; color: #ffffff; text-align: left; padding: 0.78rem 0.95rem; font-size: 0.78rem; font-weight: 700; }
    thead th.num, tbody td.num { text-align: center; }
    tbody td { padding: 0.75rem 0.95rem; border-bottom: 1px solid #efe7df; vertical-align: middle; }
    tbody tr.fila-impar { background-color: #ffffff; }
    tbody tr.fila-par { background-color: #fbf7f3; }
    tbody tr:hover { background-color: #f5ebe0; }

    .unit-tag { display: inline-block; background-color: #efe7df; color: #5c3a21; font-size: 0.7rem; font-weight: 700; padding: 0.12rem 0.45rem; border-radius: 5px; margin-left: 0.35rem; }
    .cat-sub { display: block; font-size: 0.73rem; color: #78716c; margin-top: 0.15rem; }
    .badge-estado { display: inline-block; padding: 0.25rem 0.65rem; border-radius: 6px; font-size: 0.72rem; font-weight: 800; }
    .estado-ok { background-color: #dcfce7; color: #15803d; }
    .estado-bajo { background-color: #fef3c7; color: #b45309; }
    .estado-agotado { background-color: #fee2e2; color: #b91c1c; }

    /* BOTONES EN FILA */
    .btn-row-editar { background-color: #462b17; color: #ffffff; border: none; padding: 0.42rem 0.78rem; border-radius: 6px; font-size: 0.78rem; font-weight: 700; cursor: pointer; }
    .btn-row-merma { background-color: #c2410c; color: #ffffff; border: none; padding: 0.42rem 0.78rem; border-radius: 6px; font-size: 0.78rem; font-weight: 700; cursor: pointer; }
    .btn-row-eliminar { background-color: #b91c1c; color: #ffffff; border: none; padding: 0.42rem 0.68rem; border-radius: 6px; font-size: 0.78rem; font-weight: 700; cursor: pointer; }

    /* VISIBILIDAD DINÁMICA SEGÚN EL BOTÓN DEL PANEL */
    #tabla-exportar.sin-acciones th.col-accion,
    #tabla-exportar.sin-acciones td.col-accion { display: none !important; }
    #tabla-exportar td.col-accion button,
    #tabla-exportar td.col-accion form { display: none; }
    #tabla-exportar.modo-editar td.col-accion .btn-row-editar { display: inline-block !important; }
    #tabla-exportar.modo-merma td.col-accion .btn-row-merma { display: inline-block !important; }
    #tabla-exportar.modo-eliminar td.col-accion form { display: inline-block !important; }

    /* PAGINACIÓN Y MODALES */
    .paginacion-bar { display: flex; justify-content: space-between; align-items: center; margin-top: 1rem; padding-top: 0.75rem; }
    .btn-pag { background-color: #382315; color: #ffffff; border: none; padding: 0.48rem 0.9rem; border-radius: 8px; font-size: 0.8rem; font-weight: 700; cursor: pointer; }
    .btn-pag:disabled { background-color: #d6ccc2; color: #78716c; cursor: not-allowed; }
    .modal-overlay { position: fixed; inset: 0; background: rgba(28, 16, 8, 0.65); display: none; justify-content: center; align-items: center; z-index: 1000; padding: 1rem; }
    .modal-box { background: #ffffff; border-radius: 14px; width: 100%; max-width: 480px; padding: 1.5rem; box-shadow: 0 20px 40px rgba(0,0,0,0.3); }
    .modal-header { display: flex; justify-content: space-between; align-items: center; border-bottom: 1px solid #efe7df; padding-bottom: 0.75rem; margin-bottom: 1rem; }
    .modal-header h2 { font-size: 1.15rem; color: #2b180c; }
    .btn-cerrar-modal { background: none; border: none; font-size: 1.3rem; cursor: pointer; color: #78716c; }
    .form-group { margin-bottom: 0.85rem; }
    .form-group label { display: block; font-size: 0.8rem; font-weight: 700; color: #44403c; margin-bottom: 0.3rem; }
    .form-group input, .form-group select { width: 100%; padding: 0.58rem 0.75rem; border: 1px solid #d6c7b2; border-radius: 8px; font-size: 0.88rem; }
    .form-row { display: grid; grid-template-columns: 1fr 1fr; gap: 0.75rem; }
    .modal-actions { display: flex; justify-content: flex-end; gap: 0.6rem; margin-top: 1.1rem; }

    @media print {
      .sidebar, .top-tabs, .kpi-grid, .search-wrapper, .header-actions, .paginacion-bar, th.col-accion, td.col-accion { display: none !important; }
      body, .main-area, .content-box { background: #ffffff !important; margin: 0 !important; padding: 0 !important; width: 100% !important; box-shadow: none !important; }
      #tabla-exportar tbody tr.fila-insumo { display: table-row !important; }
    }
  </style>
</head>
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
        <button type="button" id="btn-menu-editar" onclick="cambiarModoAccion('modo-editar', this)" class="menu-item">✏️ Modificar</button>
        <button type="button" id="btn-compras" onclick="activarVista('compras', this)" class="menu-item">🛒 Lista de Compras (<?= $stock_bajo + $sin_stock ?>)</button>
        <button type="button" id="btn-caducar" onclick="activarVista('caducar', this)" class="menu-item">⏳ Próximos a Caducar (<?= $por_caducar_total ?>)</button>
        <button type="button" id="btn-menu-mermas" onclick="cambiarModoAccion('modo-merma', this)" class="menu-item">🗑️ Mermas (<span id="badge-mermas">0</span>)</button>
        <?php if ($rol_usuario === 'admin'): ?>
          <button type="button" id="btn-menu-eliminar" onclick="cambiarModoAccion('modo-eliminar', this)" class="menu-item" style="color: #fca5a5;">❌ Eliminar</button>
        <?php endif; ?>
        <button type="button" class="menu-item" onclick="abrirKardex()">📕 Historial (Kardex)</button>
      </div>
      <div class="menu-grupo">
        <div class="menu-titulo">Movimientos Rápidos</div>
        <button type="button" id="btn-movimientos" onclick="activarVista('todos', this)" class="menu-item activa">
          Ver inventario
        </button>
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
              <td colspan="9" style="text-align: center; color: #b91c1c; background: #fee2e2; font-weight: 600; padding: 1.5rem;">
                ⚠️ No se encontró ningún insumo que coincida con "<span id="texto-buscado"></span>".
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
                    <strong><?= htmlspecialchars($nombreFormateado) ?></strong>
                    <span class="unit-tag"><?= $unidad ?></span>
                    <span class="cat-sub"><?= htmlspecialchars($item['categoria']) ?></span>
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
      <form method="POST" action="insumos.php">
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
              <option value="kg">kg</option>
              <option value="g">g</option>
              <option value="L">L</option>
              <option value="ml">ml</option>
              <option value="pzas">pzas</option>
              <option value="bultos">bultos</option>
              <option value="cajas">cajas</option>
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

        <div style="display:flex; gap:0.5rem; margin-top:0.5rem;">
          <button type="button" id="btn-resurtir-modal" class="btn-excel" style="flex:1;">+ Sumar Compra</button>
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
        <h2>🛒 Sumar Compra / Resurtir</h2>
        <button type="button" class="btn-cerrar-modal" onclick="cerrarResurtir()">&times;</button>
      </div>
      <form method="POST" action="insumos.php">
        <input type="hidden" name="accion" value="resurtir">
        <input type="hidden" name="id" id="resurtir-id">
        <p style="font-size:0.88rem; margin-bottom:0.85rem; color:#44403c;">
          Insumo: <strong id="resurtir-nombre"></strong>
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

  <!-- MODAL KARDEX -->
  <div id="modal-kardex" class="modal-overlay">
    <div class="modal-box" style="max-width: 680px; max-height: 85vh; display:flex; flex-direction:column;">
      <div class="modal-header">
        <h2>📕 Historial de Movimientos (Kardex)</h2>
        <button type="button" class="btn-cerrar-modal" onclick="cerrarKardex()">&times;</button>
      </div>
      <div style="overflow-y:auto; flex:1; border:1px solid #e7ddd5; border-radius:8px;">
        <table>
          <thead>
            <tr>
              <th>Fecha</th>
              <th>Tipo</th>
              <th>Detalle del Movimiento</th>
            </tr>
          </thead>
          <tbody>
            <?php if ($kardex_res && $kardex_res->num_rows > 0): ?>
              <?php while ($ev = $kardex_res->fetch_assoc()): ?>
                <tr>
                  <td style="white-space:nowrap; font-size:0.78rem; color:#78716c;"><?= date('d/m/Y H:i', strtotime($ev['fecha_evento'])) ?></td>
                  <td><span class="unit-tag"><?= htmlspecialchars($ev['tipo_evento']) ?></span></td>
                  <td style="font-size:0.82rem;"><?= htmlspecialchars($ev['detalle']) ?></td>
                </tr>
              <?php endwhile; ?>
            <?php else: ?>
              <tr><td colspan="3" style="text-align:center; padding:1.5rem; color:#78716c;">Sin movimientos registrados aún.</td></tr>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
      <div class="modal-actions">
        <button type="button" class="btn-pag" onclick="cerrarKardex()">Cerrar</button>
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
        vistaActual = 'todos';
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

      tabla.classList.remove('modo-editar', 'modo-merma', 'modo-eliminar');
      tabla.classList.add('sin-acciones');

      if (vista === 'compras') {
        if (titulo) titulo.textContent = '🛒 Lista de Compras (Stock Bajo, Sin Stock o Caducado)';
        if (headerActions) headerActions.style.display = 'none';
      } else if (vista === 'caducar') {
        if (titulo) titulo.textContent = '⏳ Insumos Próximos a Caducar (7 días)';
        if (headerActions) headerActions.style.display = 'none';
      } else {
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
        const coincideTexto = nombreNorm.includes(texto);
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

      const btnResurtirModal = document.getElementById('btn-resurtir-modal');
      if (btnResurtirModal) {
        btnResurtirModal.onclick = function() {
          cerrarModificar();
          abrirResurtir(id, nombre, unidad);
        };
      }
    }
    function cerrarModificar() { document.getElementById('modal-modificar').style.display = 'none'; }

    function abrirResurtir(id, nombre, unidad) {
      document.getElementById('modal-resurtir').style.display = 'flex';
      document.getElementById('resurtir-id').value = id;
      document.getElementById('resurtir-nombre').textContent = nombre;
      document.getElementById('resurtir-unidad').textContent = unidad;
    }
    function cerrarResurtir() { document.getElementById('modal-resurtir').style.display = 'none'; }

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

    function exportarExcel() {
      const tabla = document.getElementById('tabla-exportar');
      const html = tabla.outerHTML;
      const url = 'data:application/vnd.ms-excel,' + encodeURIComponent(html);
      const a = document.createElement('a');
      a.href = url;
      a.download = 'Inventario_BakeStock.xls';
      a.click();
    }

    document.addEventListener('DOMContentLoaded', () => aplicarFiltros(true));
  </script>
</body>
</html>
