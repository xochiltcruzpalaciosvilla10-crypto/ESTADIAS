<?php
session_start();
date_default_timezone_set('America/Mexico_City');

$conn = new mysqli("localhost", "root", "", "insumos");
if ($conn->connect_error) {
    die("Error de conexión: " . $conn->connect_error);
}
$conn->set_charset("utf8mb4");

$usuario_activo = $_SESSION['usuario'] ?? 'Admin';
$error = "";

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $nombre = mb_convert_case(trim($_POST['nombre'] ?? ''), MB_CASE_TITLE, "UTF-8");
    $categoria = $_POST['categoria'] ?? 'Secos y Harinas';
    $unidad = $_POST['unidad'] ?? 'bultos';
    $entrada = floatval($_POST['entrada'] ?? 0);
    $en_uso = min($entrada, max(0, floatval($_POST['en_uso'] ?? 0)));
    $minimo = floatval($_POST['minimo'] ?? 2);
    $caducidad = !empty($_POST['fecha_caducidad']) ? $_POST['fecha_caducidad'] : null;

    if ($nombre !== '') {
        // 1. Verificar si ya existe un insumo con el mismo nombre
       $check = $conn->prepare("SELECT id FROM inventario_insumos WHERE LOWER(nombre) = LOWER(?) AND activo = 1 LIMIT 1");
        $check->bind_param("s", $nombre);
        $check->execute();
        $check->store_result();

        if ($check->num_rows > 0) {
            $error = "⚠️ El insumo «" . htmlspecialchars($nombre) . "» ya está registrado en el inventario. Si deseas sumar más cantidad, edítalo desde la lista principal.";
            $check->close();
        } else {
            $check->close();
            $stmt = $conn->prepare("INSERT INTO inventario_insumos (nombre, categoria, unidad, entrada, en_uso, minimo, fecha_caducidad) VALUES (?, ?, ?, ?, ?, ?, ?)");
            $stmt->bind_param("sssddds", $nombre, $categoria, $unidad, $entrada, $en_uso, $minimo, $caducidad);
            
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
?>

<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Registrar Nuevo Insumo | BakeStock</title>
  <link rel="stylesheet" href="nuevo_insumo.css">
    <style>
* {
  box-sizing: border-box;
  margin: 0;
  padding: 0;
}

body {
  background-color: #937f6c !important; /* Fondo café claro / taupe exacto */
  color: #362215;
  font-family: system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif;
  min-height: 100vh;
  display: flex !important;
  flex-direction: column;
  align-items: center;
  padding: 1.5rem 1rem;
}

/* BARRA SUPERIOR CREMA */
.top-bar {
  background-color: #faf6f0;
  width: 100%;
  max-width: 1120px;
  padding: 0.9rem 1.75rem;
  border-radius: 0.75rem;
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 1rem;
  box-shadow: 0 4px 12px rgba(0, 0, 0, 0.12);
  margin-bottom: 1.75rem;
}

.top-left {
  font-size: 0.9rem;
  font-weight: 700;
  color: #42210b;
}

.top-title {
  font-size: 1.15rem;
  font-weight: 800;
  color: #362215;
}

.btn-volver {
  background-color: #d69449; /* Botón miel / caramelo exacto */
  color: #2b1a0f;
  text-decoration: none;
  padding: 0.5rem 1.1rem;
  border-radius: 0.45rem;
  font-size: 0.82rem;
  font-weight: 700;
  transition: background 0.2s;
}

.btn-volver:hover {
  background-color: #c28036;
}

/* CONTENEDOR Y TARJETA BLANCA CENTRAL */
.form-wrapper {
  width: 100%;
  display: flex;
  justify-content: center;
}

.form-card {
  background-color: #ffffff;
  width: 100%;
  max-width: 440px; /* Ancho vertical esbelto igual que anadir.php */
  padding: 2rem 2.25rem;
  border-radius: 0.85rem;
  box-shadow: 0 10px 25px rgba(0, 0, 0, 0.18);
}

.form-vertical {
  display: flex;
  flex-direction: column;
  gap: 1rem;
}

.campo label {
  display: block;
  font-size: 0.78rem;
  font-weight: 700;
  color: #362215;
  margin-bottom: 0.35rem;
}

.campo input,
.campo select {
  width: 100%;
  background-color: #faf8f5;
  border: 1px solid #e5ddd5;
  border-radius: 0.45rem;
  padding: 0.65rem 0.85rem;
  font-size: 0.88rem;
  color: #362215;
  outline: none;
  transition: border-color 0.2s, background 0.2s;
}

.campo input:focus,
.campo select:focus {
  border-color: #937f6c;
  background-color: #ffffff;
}

/* BOTÓN ANCHO CAFÉ CHOCOLATE OSCURO */
.btn-guardar {
  width: 100%;
  background-color: #42210b;
  color: #ffffff;
  border: none;
  padding: 0.8rem 1rem;
  border-radius: 0.45rem;
  font-size: 0.88rem;
  font-weight: 700;
  cursor: pointer;
  margin-top: 0.5rem;
  transition: background 0.2s;
}

.btn-guardar:hover {
  background-color: #2b1507;
}

/* RESPONSIVO PARA CELULAR */
@media (max-width: 550px) {
  .top-bar {
    flex-direction: column;
    text-align: center;
    padding: 1rem;
  }
  .form-card {
    padding: 1.5rem 1.25rem;
  }
}
/* 1. Botón de abajo (Guardar Insumo): Tono caramelo suave con relleno deslizante */
form button {
  background: #f5ebe0 !important; /* Crema caramelo bajito */
  color: #5c3c26 !important;
  border: 1.5px solid #d5bdaf !important;
  border-radius: 10px !important;
  font-weight: 700 !important;
  cursor: pointer;
  position: relative;
  overflow: hidden;
  z-index: 1;
  box-shadow: 0 3px 10px rgba(92, 60, 38, 0.1);
  transition: all 0.3s cubic-bezier(0.25, 0.8, 0.25, 1);
}

/* Capa de relleno cálido que sube suavemente al pasar el cursor */
form button::before {
  content: "";
  position: absolute;
  bottom: 0;
  left: 0;
  width: 100%;
  height: 0%;
  background: #e3d5ca; /* Tono café con leche muy suave */
  z-index: -1;
  transition: height 0.28s ease;
}

form button:hover {
  transform: translateY(-2px);
  border-color: #b08968 !important;
  color: #382315 !important;
  box-shadow: 0 6px 16px rgba(176, 137, 104, 0.25);
}

form button:hover::before {
  height: 100%;
}

form button:active {
  transform: scale(0.97);
}

/* 2. Botón de arriba (Cancelar y regresar): Tono durazno/crema pastel */
header a, header button, .top-bar a, .top-bar button, a[href*="insumos"] {
  background: #fff3e6 !important; /* Durazno muy bajito */
  color: #9c6644 !important;
  border: 1px solid #eddcd2 !important;
  border-radius: 8px !important;
  font-weight: 600 !important;
  box-shadow: 0 2px 6px rgba(156, 102, 68, 0.1);
  transition: all 0.25s ease !important;
  cursor: pointer;
}

header a:hover, header button:hover, .top-bar a:hover, .top-bar button:hover, a[href*="insumos"]:hover {
  background: #ffe8d6 !important;
  color: #7f4f24 !important;
  border-color: #ddb892 !important;
  transform: translateY(-1px) translateX(-3px); /* Se recorre poquito a la izquierda */
  box-shadow: 0 4px 12px rgba(221, 184, 146, 0.3);
}

header a:active, header button:active, .top-bar a:active, .top-bar button:active, a[href*="insumos"]:active {
  transform: scale(0.96);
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

      <form method="POST" action="nuevo_insumo.php" class="form-vertical" autocomplete="off">
  
  <div class="campo">
    <label for="nombre">Nombre del insumo:</label>
    <input type="text" id="nombre" name="nombre" placeholder="Ej. Azúcar estándar" autocomplete="off" required autofocus>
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

        <button type="submit" class="btn-guardar">Guardar Insumo</button>
      </form>
    </div>
  </main>

<script>
const inputFecha = document.getElementById('fecha_caducidad');

// Pone las diagonales "/" solas al ir escribiendo los números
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

// Convierte "15/06/2027" a "2027-06-15" justo antes de enviarlo a PHP/MySQL
inputFecha.closest('form').addEventListener('submit', function(e) {
  const val = inputFecha.value.trim();
  if (val !== '') {
    const p = val.split('/');
    if (p.length === 3 && p[0].length === 2 && p[1].length === 2 && p[2].length === 4) {
      inputFecha.value = `${p[2]}-${p[1]}-${p[0]}`;
    } else {
      e.preventDefault();
      alert('Escribe una fecha válida de 8 números (ej. 15062027)');
    }
  }
});
    // Crear el gorro de chef que sigue el cursor
    (function () {
      const gorro = document.createElement('div');
      gorro.id = 'chef-cursor';
      gorro.innerHTML = `
        <svg viewBox="0 0 36 36" width="34" height="34" xmlns="http://w3.org">
          <!-- Copa esponjosa del gorro -->
          <path d="M10 21 C6 21, 5 15, 9 13 C8 8, 13 5, 18 7 C23 5, 28 8, 27 13 C31 15, 30 21, 26 21 Z"
                fill="#ffffff" stroke="#4a2e1b" stroke-width="2" stroke-linejoin="round"/>
          <!-- Banda inferior del gorro -->
          <rect x="10" y="21" width="16" height="7" rx="1.5"
                fill="#f7e3c6" stroke="#4a2e1b" stroke-width="2"/>
          <!-- Líneas de pliegues -->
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

