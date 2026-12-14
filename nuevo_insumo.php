<?php
session_start();
date_default_timezone_set('America/Mexico_City');

$conn = new mysqli("localhost", "root", "", "insumos");
if ($conn->connect_error) {
    die("Error de conexión: " . $conn->connect_error);
}
$conn->set_charset("utf8mb4");

// Crea la columna imagen automáticamente si no existe
try { $conn->query("ALTER TABLE inventario_insumos ADD COLUMN imagen VARCHAR(255) NULL"); } catch (Throwable $e) {}

$usuario_activo = $_SESSION['usuario'] ?? 'Admin';
$error = "";

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $nombre = mb_convert_case(trim($_POST['nombre'] ?? ''), MB_CASE_TITLE, "UTF-8");
    $categoria = $_POST['categoria'] ?? 'Secos y Harinas';
    $unidad = $_POST['unidad'] ?? 'bultos';
    $entrada = floatval($_POST['entrada'] ?? 0);
    $en_uso = min($entrada, max(0, floatval($_POST['en_uso'] ?? 0)));
    $minimo = floatval($_POST['minimo'] ?? 2);
    $caducidad = (!empty($_POST['fecha_caducidad']) && $_POST['fecha_caducidad'] !== '0000-00-00') ? $_POST['fecha_caducidad'] : null;

    if ($nombre !== '') {
        $check = $conn->prepare("SELECT id FROM inventario_insumos WHERE LOWER(nombre) = LOWER(?) AND activo = 1 LIMIT 1");
        $check->bind_param("s", $nombre);
        $check->execute();
        $check->store_result();

        if ($check->num_rows > 0) {
            $error = "⚠️ El insumo «" . htmlspecialchars($nombre) . "» ya está registrado en el inventario. Si deseas sumar más cantidad, edítalo desde la lista principal.";
            $check->close();
        } else {
            $check->close();

            // Procesar la imagen (es opcional)
            $nombre_imagen = null;
            if (isset($_FILES['imagen']) && $_FILES['imagen']['error'] === UPLOAD_ERR_OK) {
                $carpeta = 'img_insumos/';
                if (!is_dir($carpeta)) {
                    mkdir($carpeta, 0777, true);
                }
                $ext = strtolower(pathinfo($_FILES['imagen']['name'], PATHINFO_EXTENSION));
                $permitidas = ['jpg', 'jpeg', 'png', 'webp', 'gif', 'jfif'];
                if (in_array($ext, $permitidas)) {
                    $nombre_imagen = uniqid('insumo_') . '.' . $ext;
                    move_uploaded_file($_FILES['imagen']['tmp_name'], $carpeta . $nombre_imagen);
                } else {
                    $error = "⚠️ Formato de imagen no válido. Usa JPG, PNG, WEBP o JFIF.";
                }
            }

            if ($error === "") {
                $stmt = $conn->prepare("INSERT INTO inventario_insumos (nombre, categoria, unidad, entrada, en_uso, minimo, fecha_caducidad, imagen) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
                $stmt->bind_param("sssdddss", $nombre, $categoria, $unidad, $entrada, $en_uso, $minimo, $caducidad, $nombre_imagen);
                
                if ($stmt->execute()) {
                    $nuevo_id = $stmt->insert_id;
                    $detalle = "Agregó '$nombre' ($usuario_activo): Entrada $entrada $unidad";
                    
                    $stmtEv = $conn->prepare("INSERT INTO eventos_insumos (insumo_id, tipo_evento, detalle, fecha_evento) VALUES (?, 'ALTA', ?, NOW())");
                    if ($stmtEv) {
                        $stmtEv->bind_param("is", $nuevo_id, $detalle);
                        $stmtEv->execute();
                        $stmtEv->close();
                    }
                }
                $stmt->close();

                header("Location: insumos.php");
                exit;
            }
        }
    }
}
?>

?>
<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>BakeStock | Alta de Insumos</title>
  <link rel="stylesheet" href="nuevo_insumo.css">
  <style>
    * { box-sizing: border-box; margin: 0; padding: 0; }
    body { background-color: #937f6c !important; color: #362215; font-family: system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif; min-height: 100vh; display: flex !important; flex-direction: column; align-items: center; padding: 1.5rem 1rem; }
    .top-bar { background-color: #faf6f0; width: 100%; max-width: 1120px; padding: 0.9rem 1.75rem; border-radius: 0.75rem; display: flex; justify-content: space-between; align-items: center; gap: 1rem; box-shadow: 0 4px 12px rgba(0, 0, 0, 0.12); margin-bottom: 1.75rem; }
    .top-left { font-size: 0.9rem; font-weight: 700; color: #42210b; }
    .top-title { font-size: 1.15rem; font-weight: 800; color: #362215; }
    .btn-volver { background-color: #d69449; color: #2b1a0f; text-decoration: none; padding: 0.5rem 1.1rem; border-radius: 0.45rem; font-size: 0.82rem; font-weight: 700; transition: background 0.2s; }
    .btn-volver:hover { background-color: #c28036; }
    .form-wrapper { width: 100%; display: flex; justify-content: center; }
    .form-card { background-color: #ffffff; width: 100%; max-width: 440px; padding: 2rem 2.25rem; border-radius: 0.85rem; box-shadow: 0 10px 25px rgba(0, 0, 0, 0.18); }
    .form-vertical { display: flex; flex-direction: column; gap: 1rem; }
    .campo label { display: block; font-size: 0.78rem; font-weight: 700; color: #362215; margin-bottom: 0.35rem; }
    .campo input, .campo select { width: 100%; background-color: #faf8f5; border: 1px solid #e5ddd5; border-radius: 0.45rem; padding: 0.65rem 0.85rem; font-size: 0.88rem; color: #362215; outline: none; transition: border-color 0.2s, background 0.2s; }
    .campo input:focus, .campo select:focus { border-color: #937f6c; background-color: #ffffff; }
    .btn-guardar { width: 100%; background-color: #42210b; color: #ffffff; border: none; padding: 0.8rem 1rem; border-radius: 0.45rem; font-size: 0.88rem; font-weight: 700; cursor: pointer; margin-top: 0.5rem; transition: background 0.2s; }
    .btn-guardar:hover { background-color: #2b1507; }
    @media (max-width: 550px) { .top-bar { flex-direction: column; text-align: center; padding: 1rem; } .form-card { padding: 1.5rem 1.25rem; } }
    form button { background: #f5ebe0 !important; color: #5c3c26 !important; border: 1.5px solid #d5bdaf !important; border-radius: 10px !important; font-weight: 700 !important; cursor: pointer; position: relative; overflow: hidden; z-index: 1; box-shadow: 0 3px 10px rgba(92, 60, 38, 0.1); transition: all 0.3s cubic-bezier(0.25, 0.8, 0.25, 1); }
    form button::before { content: ""; position: absolute; bottom: 0; left: 0; width: 100%; height: 0%; background: #e3d5ca; z-index: -1; transition: height 0.28s ease; }
    form button:hover { transform: translateY(-2px); border-color: #b08968 !important; color: #382315 !important; box-shadow: 0 6px 16px rgba(176, 137, 104, 0.25); }
    form button:hover::before { height: 100%; }
    form button:active { transform: scale(0.97); }
    header a, header button, .top-bar a, .top-bar button, a[href*="insumos"] { background: #fff3e6 !important; color: #9c6644 !important; border: 1px solid #eddcd2 !important; border-radius: 8px !important; font-weight: 600 !important; box-shadow: 0 2px 6px rgba(156, 102, 68, 0.1); transition: all 0.25s ease !important; cursor: pointer; }
    header a:hover, header button:hover, .top-bar a:hover, .top-bar button:hover, a[href*="insumos"]:hover { background: #ffe8d6 !important; color: #7f4f24 !important; border-color: #ddb892 !important; transform: translateY(-1px) translateX(-3px); box-shadow: 0 4px 12px rgba(221, 184, 146, 0.3); }
    header a:active, header button:active, .top-bar a:active, .top-bar button:active, a[href*="insumos"]:active { transform: scale(0.96); }
    html, body, * { cursor: none !important; }
    #chef-cursor { position: fixed; top: 0; left: 0; width: 34px; height: 34px; pointer-events: none; z-index: 999999; transform: translate(-25%, -20%); filter: drop-shadow(0 0 6px rgba(250, 204, 21, 0.85)) drop-shadow(0 2px 4px rgba(74, 46, 27, 0.45)); transition: transform 0.14s ease-out, filter 0.14s ease-out; }
    #chef-cursor.clic { transform: translate(-25%, -20%) rotate(-18deg) scale(1.22); filter: drop-shadow(0 0 12px rgba(253, 224, 71, 1)) drop-shadow(0 0 20px rgba(245, 158, 11, 0.9)); }
  </style>
</head>
<body>
  <!-- BARRA SUPERIOR FLOTANTE -->
  <header class="top-bar">
    <span class="top-left">Añadir</span>
    <h1 class="top-title">Registrar Nuevo Insumo</h1>
    <a href="insumos.php" class="btn-volver">← Cancelar y regresar</a>
  </header>

  <!-- TARJETA BLANCA CENTRAL -->
  <main class="form-wrapper">
    <div class="form-card">
      <?php if ($error !== ""): ?>
        <div style="background:#fee2e2; border:1.5px solid #ef4444; color:#991b1b; padding:0.75rem 1rem; border-radius:0.5rem; margin-bottom:1.1rem; font-size:0.83rem; font-weight:600; line-height:1.4;">
          <?= $error ?>
        </div>
      <?php endif; ?>

      <form method="POST" action="nuevo_insumo.php" class="form-vertical" autocomplete="off" enctype="multipart/form-data">
        <div class="campo">
          <label for="nombre">Nombre del insumo:</label>
          <input type="text" id="nombre" name="nombre" spellcheck="true" lang="es" placeholder="Ej. Azúcar estándar" autocomplete="off" required autofocus>
        </div>

        <div class="campo">
          <label for="categoria">Categoría:</label>
          <select id="categoria" name="categoria">
            <option value="Secos y Harinas">Secos y Harinas</option>
            <option value="Lácteos y Refrigerados">Lácteos y Refrigerados</option>
            <option value="Rellenos y Decoración">Rellenos y Decoración</option>
            <option value="Empaques">Empaques</option>
          </select>
        </div>

        <div class="campo">
          <label for="unidad">Unidad de medida:</label>
          <select id="unidad" name="unidad">
            <option value="Bultos">Bultos</option>
            <option value="kg">Kilogramos (kg)</option>
            <option value="g">Gramos (g)</option>
            <option value="Litros">Litros</option>
            <option value="Rejas">Rejas</option>
            <option value="Cubetas">Cubetas</option>
            <option value="Cajas">Cajas</option>
            <option value="Paquetes">Paquetes</option>
            <option value="Piezas">Piezas</option>
          </select>
        </div>

        <div class="campo">
          <label for="entrada">Entrada:</label>
          <input type="number" id="entrada" name="entrada" placeholder="0" step="0.01" min="0" required>
        </div>

        <div class="campo">
          <label for="en_uso">En uso:</label>
          <input type="number" id="en_uso" name="en_uso" placeholder="0" step="0.01" min="0">
        </div>

        <div class="campo">
          <label for="minimo">Stock mínimo (alerta):</label>
          <input type="number" id="minimo" name="minimo" placeholder="0" step="0.01" min="0" required>
        </div>

        <div class="campo">
          <label for="fecha_caducidad">Fecha de caducidad:</label>
          <input type="text" id="fecha_caducidad" name="fecha_caducidad" placeholder="dd/mm/aaaa" maxlength="10" autocomplete="off">
        </div>

                <div class="campo">
          <label for="imagen">Imagen del insumo (opcional):</label>
          <input type="file" id="imagen" name="imagen" accept="image/*">
        </div>


        <button type="submit" class="btn-guardar">Guardar Insumo</button>
      </form>
    </div>
  </main>

<script>
const inputNombre = document.getElementById('nombre');
const selectCategoria = document.getElementById('categoria');
const inputFecha = document.getElementById('fecha_caducidad');
const cajaFecha = inputFecha.closest('.campo');
const formulario = inputFecha.closest('form');

function capitalizarPrimeraLetra() {
  let texto = inputNombre.value.trim();
  if (texto.length > 0) {
    inputNombre.value = texto.charAt(0).toUpperCase() + texto.slice(1);
  }
}

inputNombre.addEventListener('blur', capitalizarPrimeraLetra);
inputNombre.addEventListener('keydown', function(e) {
  if (e.key === 'Enter') {
    e.preventDefault();
    capitalizarPrimeraLetra();
    selectCategoria.focus();
  }
});

function actualizarCampoFecha() {
  if (selectCategoria.value === 'Empaques') {
    cajaFecha.style.display = 'none';
    inputFecha.value = '';
  } else {
    cajaFecha.style.display = 'block';
  }
}

selectCategoria.addEventListener('change', actualizarCampoFecha);
actualizarCampoFecha();

inputFecha.addEventListener('input', function() {
  let v = this.value.replace(/\D/g, '').slice(0, 8);
  if (v.length >= 5) {
    this.value = v.slice(0, 2) + '/' + v.slice(2, 4) + '/' + v.slice(4);
  } else if (v.length >= 3) {
    this.value = v.slice(0, 2) + '/' + v.slice(2);
  } else {
    this.value = v;
  }
});

function esFechaReal(fechaStr) {
  if (!/^\d{2}\/\d{2}\/\d{4}$/.test(fechaStr)) return false;
  const [dia, mes, anio] = fechaStr.split('/').map(Number);
  if (mes < 1 || mes > 12 || anio < 2024 || anio > 2100) return false;
  const fechaObj = new Date(anio, mes - 1, dia);
  return (
    fechaObj.getFullYear() === anio &&
    fechaObj.getMonth() === mes - 1 &&
    fechaObj.getDate() === dia
  );
}

formulario.addEventListener('submit', function(e) {
  capitalizarPrimeraLetra();

  const esEmpaque = (selectCategoria.value === 'Empaques');
  const valFecha = inputFecha.value.trim();

  if (!esEmpaque && valFecha === '') {
    e.preventDefault();
    alert('⚠️ La fecha de caducidad es obligatoria para la categoría "' + selectCategoria.value + '".');
    inputFecha.focus();
    return;
  }

  if (valFecha !== '') {
    if (!esFechaReal(valFecha)) {
      e.preventDefault();
      alert('⚠️ Error: La fecha "' + valFecha + '" no existe en el calendario.\nEscribe una fecha real (ej. 15/06/2027).');
      inputFecha.focus();
      return;
    }

    const [d, m, a] = valFecha.split('/').map(Number);
    const fechaIngresada = new Date(a, m - 1, d);
    const hoy = new Date();
    hoy.setHours(0, 0, 0, 0);

    if (fechaIngresada < hoy) {
      if (!confirm('⏳ Aviso: La fecha "' + valFecha + '" ya pasó (se registrará como CADUCADO).\n\n¿Seguro que deseas guardarla así?')) {
        e.preventDefault();
        inputFecha.focus();
        return;
      }
    }

    inputFecha.value = `${a}-${String(m).padStart(2, '0')}-${String(d).padStart(2, '0')}`;
  }
});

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
