<?php
/**
 * Controlador de Gestión de Infraestructura & Redes IP, Bóveda de Accesos IT y Personal
 */
require_once __DIR__ . '/../../config/auth.php';
require_once __DIR__ . '/../../config/conexion.php';
require_once __DIR__ . '/../../config/security.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Location: index.php');
    exit;
}

require_login();
csrf_require();

$db = Database::getConexion();
$action = trim((string) ($_POST['action'] ?? ($_GET['action'] ?? '')));

// ==========================================
// 1. GUARDAR / EDITAR DISPOSITIVO IP DE RED
// ==========================================
if ($action === 'save_dispositivo' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $dev_id = !empty($_POST['dev_id']) ? (int)$_POST['dev_id'] : null;
    $sucursal_id = !empty($_POST['sucursal_id']) ? (int)$_POST['sucursal_id'] : null;
    $nombre_dispositivo = trim($_POST['nombre_dispositivo'] ?? '');
    $tipo = $_POST['tipo'] ?? 'Switch Managed';
    $marca = trim($_POST['marca'] ?? '');
    $modelo = trim($_POST['modelo'] ?? '');
    $serie_mac = trim($_POST['serie_mac'] ?? '');
    $ip_direccion = trim($_POST['ip_direccion'] ?? '');
    $mascara_vlan = trim($_POST['mascara_vlan'] ?? '');
    $puertos = trim($_POST['puertos'] ?? '');
    $usuario_admin = trim($_POST['usuario_admin'] ?? '');
    $password_plano = $_POST['password_admin'] ?? '';
    $url_gestion = trim($_POST['url_gestion'] ?? '');
    $ubicacion_rack = trim($_POST['ubicacion_rack'] ?? '');
    $estado = $_POST['estado'] ?? 'Operativo';
    $notas = trim($_POST['notas'] ?? '');

    if (empty($nombre_dispositivo) || empty($ip_direccion)) {
        $_SESSION['flash_error'] = "El nombre del dispositivo y la dirección IP son obligatorios.";
        header('Location: index.php?tab=equipos_red');
        exit;
    }

    try {
        if ($dev_id) {
            // Edición
            if (!empty($password_plano)) {
                $password_cifrado = Security::encrypt($password_plano);
                $stmt = $db->prepare("
                    UPDATE infraestructura_red SET 
                        sucursal_id = ?, nombre_dispositivo = ?, tipo = ?, marca = ?, modelo = ?, 
                        serie_mac = ?, ip_direccion = ?, mascara_vlan = ?, puertos = ?, 
                        usuario_admin = ?, password_cifrado = ?, url_gestion = ?, 
                        ubicacion_rack = ?, estado = ?, notas = ?
                    WHERE id = ?
                ");
                $stmt->execute([
                    $sucursal_id, $nombre_dispositivo, $tipo, $marca, $modelo,
                    $serie_mac, $ip_direccion, $mascara_vlan, $puertos,
                    $usuario_admin, $password_cifrado, $url_gestion,
                    $ubicacion_rack, $estado, $notas, $dev_id
                ]);
            } else {
                $stmt = $db->prepare("
                    UPDATE infraestructura_red SET 
                        sucursal_id = ?, nombre_dispositivo = ?, tipo = ?, marca = ?, modelo = ?, 
                        serie_mac = ?, ip_direccion = ?, mascara_vlan = ?, puertos = ?, 
                        usuario_admin = ?, url_gestion = ?, 
                        ubicacion_rack = ?, estado = ?, notas = ?
                    WHERE id = ?
                ");
                $stmt->execute([
                    $sucursal_id, $nombre_dispositivo, $tipo, $marca, $modelo,
                    $serie_mac, $ip_direccion, $mascara_vlan, $puertos,
                    $usuario_admin, $url_gestion,
                    $ubicacion_rack, $estado, $notas, $dev_id
                ]);
            }
            $_SESSION['flash_success'] = "Dispositivo de Red <b>" . htmlspecialchars($nombre_dispositivo) . "</b> actualizado correctamente.";
        } else {
            // Registro Nuevo
            $password_cifrado = !empty($password_plano) ? Security::encrypt($password_plano) : null;
            $stmt = $db->prepare("
                INSERT INTO infraestructura_red (
                    sucursal_id, nombre_dispositivo, tipo, marca, modelo, 
                    serie_mac, ip_direccion, mascara_vlan, puertos, 
                    usuario_admin, password_cifrado, url_gestion, 
                    ubicacion_rack, estado, notas
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([
                $sucursal_id, $nombre_dispositivo, $tipo, $marca, $modelo,
                $serie_mac, $ip_direccion, $mascara_vlan, $puertos,
                $usuario_admin, $password_cifrado, $url_gestion,
                $ubicacion_rack, $estado, $notas
            ]);
            $_SESSION['flash_success'] = "Dispositivo de Red <b>" . htmlspecialchars($nombre_dispositivo) . "</b> registrado exitosamente.";
        }
    } catch (Throwable $e) {
        error_log('Error save_dispositivo: ' . $e->getMessage());
        $_SESSION['flash_error'] = 'Ocurrió un error interno al guardar el dispositivo.';
    }

    header('Location: index.php?tab=equipos_red');
    exit;
}

// ==========================================
// 2. ELIMINAR DISPOSITIVO DE RED
// ==========================================
if ($action === 'delete_dispositivo') {
    require_admin();
    $dev_id = (int) ($_POST['id'] ?? 0);
    try {
        if ($dev_id > 0) {
            $stmt = $db->prepare("DELETE FROM infraestructura_red WHERE id = ?");
            $stmt->execute([$dev_id]);
            $_SESSION['flash_success'] = "Dispositivo eliminado del inventario de infraestructura.";
        }
    } catch (Throwable $e) {
        error_log('Error delete_dispositivo: ' . $e->getMessage());
        $_SESSION['flash_error'] = 'Ocurrió un error interno al eliminar el dispositivo.';
    }
    header('Location: index.php?tab=equipos_red');
    exit;
}

// ==========================================
// 3. IMPORTACIÓN MASIVA DE INFRAESTRUCTURA & REDES (CSV / XLSX)
// ==========================================
if ($action === 'import_infra_csv' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $redirect = $_GET['redirect'] ?? '';
    $retUrl = ($redirect === 'config') ? BASE_URL . 'modules/configuracion/index.php' : 'index.php?tab=equipos_red';

    if ($errCsv = validate_csv_upload($_FILES['archivo_csv'] ?? null, false)) {
        $_SESSION['flash_error'] = $errCsv;
        header("Location: $retUrl");
        exit;
    }

    $tmpPath = $_FILES['archivo_csv']['tmp_name'];
    $fileName = $_FILES['archivo_csv']['name'];
    $ext = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));

    $sucursalesDb = $db->query("SELECT id, nombre FROM sucursales")->fetchAll(PDO::FETCH_ASSOC);
    $defaultSucId = !empty($sucursalesDb[0]['id']) ? $sucursalesDb[0]['id'] : 1;

    $itemsToImport = [];

    if ($ext === 'csv') {
        $rawContent = file_get_contents($tmpPath);
        $rawContent = str_replace(["\r\n", "\r"], "\n", $rawContent);
        $rawContent = preg_replace('/\xEF\xBB\xBF/', '', $rawContent);
        $allLines = explode("\n", $rawContent);

        $delimiter = ',';
        foreach ($allLines as $l) {
            if (trim($l) !== '') {
                if (substr_count($l, ';') > substr_count($l, ',')) $delimiter = ';';
                break;
            }
        }

        $header = null;
        foreach ($allLines as $line) {
            $lineStr = trim($line);
            if ($lineStr === '' || strpos($lineStr, '#') === 0) continue;
            $row = str_getcsv($lineStr, $delimiter);

            if (!$header) {
                $header = array_map(fn($h) => strtolower(trim($h)), $row);
                continue;
            }

            if (count($row) < 2) continue;

            $data = [];
            foreach ($header as $i => $hName) {
                $data[$hName] = trim($row[$i] ?? '');
            }

            $nombre = $data['nombre_dispositivo'] ?? ($data['nombre'] ?? ($row[0] ?? ''));
            $tipo = $data['tipo'] ?? ($row[1] ?? 'Switch Managed');
            $sucName = $data['sucursal'] ?? ($row[3] ?? '');
            $ip = $data['ip_direccion'] ?? ($data['ip'] ?? ($row[4] ?? ''));
            $vlan = $data['mascara_vlan'] ?? ($data['vlan'] ?? ($row[5] ?? ''));
            $marca = $data['marca'] ?? ($row[6] ?? '');
            $modelo = $data['modelo'] ?? ($row[7] ?? '');
            $serie = $data['serie_mac'] ?? ($data['serie'] ?? ($row[8] ?? ''));
            $puertos = $data['puertos'] ?? ($row[9] ?? '');
            $uAdmin = $data['usuario_admin'] ?? ($data['usuario'] ?? ($row[10] ?? ''));
            $pAdmin = $data['password_admin'] ?? ($data['password'] ?? ($row[11] ?? ''));
            $url = $data['url_gestion'] ?? ($data['url'] ?? ($row[12] ?? ''));
            $rack = $data['ubicacion_rack'] ?? ($data['rack'] ?? ($row[13] ?? ''));
            $estado = $data['estado'] ?? ($row[14] ?? 'Operativo');
            $notas = $data['notas'] ?? ($row[15] ?? '');

            if (empty($nombre) && empty($ip)) continue;
            if (strcasecmp($nombre, 'nombre_dispositivo') === 0 || strcasecmp($nombre, 'nombre') === 0) continue;

            $sucId = $defaultSucId;
            if (!empty($sucName)) {
                foreach ($sucursalesDb as $sDb) {
                    if (strpos(strtolower($sDb['nombre']), strtolower($sucName)) !== false || strpos(strtolower($sucName), strtolower($sDb['nombre'])) !== false) {
                        $sucId = $sDb['id'];
                        break;
                    }
                }
            }

            $itemsToImport[] = [
                'sucursal_id' => $sucId,
                'nombre_dispositivo' => $nombre ?: ($tipo . ' ' . $marca . ' ' . $modelo),
                'tipo' => $tipo ?: 'Switch Managed',
                'marca' => $marca,
                'modelo' => $modelo,
                'serie_mac' => $serie,
                'ip_direccion' => $ip ?: '192.168.1.1',
                'mascara_vlan' => $vlan,
                'puertos' => $puertos,
                'usuario_admin' => $uAdmin,
                'password_cifrado' => !empty($pAdmin) ? Security::encrypt($pAdmin) : null,
                'url_gestion' => $url,
                'ubicacion_rack' => $rack,
                'estado' => $estado ?: 'Operativo',
                'notas' => $notas
            ];
        }
    }

    $importados = 0;
    $stmtIns = $db->prepare("
        INSERT INTO infraestructura_red (
            sucursal_id, nombre_dispositivo, tipo, marca, modelo, 
            serie_mac, ip_direccion, mascara_vlan, puertos, 
            usuario_admin, password_cifrado, url_gestion, 
            ubicacion_rack, estado, notas
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");

    foreach ($itemsToImport as $item) {
        try {
            $stmtIns->execute([
                $item['sucursal_id'], $item['nombre_dispositivo'], $item['tipo'], $item['marca'], $item['modelo'],
                $item['serie_mac'], $item['ip_direccion'], $item['mascara_vlan'], $item['puertos'],
                $item['usuario_admin'], $item['password_cifrado'], $item['url_gestion'],
                $item['ubicacion_rack'], $item['estado'], $item['notas']
            ]);
            $importados++;
        } catch (Throwable $ex) {
            // Ignorar duplicados o errores en filas individuales
        }
    }

    $_SESSION['flash_success'] = "Se importaron exitosamente {$importados} dispositivos de red e infraestructura.";

    header("Location: $retUrl");
    exit;
}

// ==========================================
// 6. IMPORTACIÓN MASIVA DE BÓVEDA WEB IT (CSV / XLSX)
// ==========================================
if ($action === 'import_web_csv' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $redirect = $_GET['redirect'] ?? '';
    $retUrl = ($redirect === 'config') ? BASE_URL . 'modules/configuracion/index.php' : '../usuarios/index.php?tab=boveda';

    if ($errCsv = validate_csv_upload($_FILES['archivo_csv'] ?? null, false)) {
        $_SESSION['flash_error'] = $errCsv;
        header("Location: $retUrl");
        exit;
    }

    $tmpPath = $_FILES['archivo_csv']['tmp_name'];
    $rawContent = file_get_contents($tmpPath);
    $rawContent = str_replace(["\r\n", "\r"], "\n", $rawContent);
    $rawContent = preg_replace('/\xEF\xBB\xBF/', '', $rawContent);
    $allLines = explode("\n", $rawContent);

    $delimiter = ',';
    foreach ($allLines as $l) {
        if (trim($l) !== '') {
            if (substr_count($l, ';') > substr_count($l, ',')) $delimiter = ';';
            break;
        }
    }

    $header = null;
    $importados = 0;
    $stmtIns = $db->prepare("INSERT INTO credenciales_web (plataforma, url_acceso, usuario, password_cifrado, notas) VALUES (?, ?, ?, ?, ?)");

    foreach ($allLines as $line) {
        $lineStr = trim($line);
        if ($lineStr === '' || strpos($lineStr, '#') === 0) continue;
        $row = str_getcsv($lineStr, $delimiter);

        if (!$header) {
            $header = array_map(fn($h) => strtolower(trim($h)), $row);
            continue;
        }

        if (count($row) < 2) continue;

        $data = [];
        foreach ($header as $i => $hName) {
            $data[$hName] = trim($row[$i] ?? '');
        }

        $plat = $data['plataforma'] ?? ($row[0] ?? '');
        $url = $data['url_acceso'] ?? ($data['url'] ?? ($row[1] ?? ''));
        $user = $data['usuario'] ?? ($row[2] ?? '');
        $pass = $data['password'] ?? ($row[3] ?? '');
        $notas = $data['notas'] ?? ($row[4] ?? '');

        if (empty($plat) || empty($user)) continue;
        if (strcasecmp($plat, 'plataforma') === 0) continue;

        try {
            $passEnc = !empty($pass) ? Security::encrypt($pass) : '';
            $stmtIns->execute([$plat, $url, $user, $passEnc, $notas]);
            $importados++;
        } catch (Throwable $ex) {}
    }

    $_SESSION['flash_success'] = "Se importaron {$importados} credenciales web a la bóveda de IT.";

    header("Location: $retUrl");
    exit;
}

// ==========================================
// 8. GESTIÓN DE SUBREDES & DIRECCIONAMIENTO IP
// ==========================================
if ($action === 'save_subred' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $subred_id = !empty($_POST['subred_id']) ? (int)$_POST['subred_id'] : null;
    $sucursal_id = !empty($_POST['sucursal_id']) ? (int)$_POST['sucursal_id'] : null;
    $nombre_red = trim($_POST['nombre_red'] ?? '');
    $segmento_cidr = trim($_POST['segmento_cidr'] ?? '');
    $gateway = trim($_POST['gateway'] ?? '');
    $vlan = trim($_POST['vlan'] ?? '');
    $rango_dhcp = trim($_POST['rango_dhcp'] ?? '');
    $dns_servers = trim($_POST['dns_servers'] ?? '1.1.1.1, 8.8.8.8');
    $tipo_red = $_POST['tipo_red'] ?? 'Datos / LAN';
    $estado = $_POST['estado'] ?? 'Activa';
    $notas = trim($_POST['notas'] ?? '');

    if (empty($sucursal_id) || empty($nombre_red) || empty($segmento_cidr) || empty($gateway)) {
        $_SESSION['flash_error'] = "Sucursal, Nombre de Red, Segmento CIDR y Gateway son requeridos.";
        header('Location: index.php?tab=matriz_ip');
        exit;
    }

    try {
        if ($subred_id) {
            $stmt = $db->prepare("
                UPDATE subredes SET 
                    sucursal_id = ?, nombre_red = ?, segmento_cidr = ?, gateway = ?,
                    vlan = ?, rango_dhcp = ?, dns_servers = ?, tipo_red = ?, estado = ?, notas = ?
                WHERE id = ?
            ");
            $stmt->execute([
                $sucursal_id, $nombre_red, $segmento_cidr, $gateway,
                $vlan, $rango_dhcp, $dns_servers, $tipo_red, $estado, $notas, $subred_id
            ]);
            $_SESSION['flash_success'] = "Subred <b>" . htmlspecialchars($nombre_red) . "</b> (" . htmlspecialchars($segmento_cidr) . ") actualizada exitosamente.";
        } else {
            $stmt = $db->prepare("
                INSERT INTO subredes (
                    sucursal_id, nombre_red, segmento_cidr, gateway,
                    vlan, rango_dhcp, dns_servers, tipo_red, estado, notas
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([
                $sucursal_id, $nombre_red, $segmento_cidr, $gateway,
                $vlan, $rango_dhcp, $dns_servers, $tipo_red, $estado, $notas
            ]);
            $_SESSION['flash_success'] = "¡Subred <b>" . htmlspecialchars($nombre_red) . "</b> (" . htmlspecialchars($segmento_cidr) . ") registrada exitosamente!";
        }
    } catch (Throwable $e) {
        error_log('Error save_subred: ' . $e->getMessage());
        $_SESSION['flash_error'] = 'Ocurrió un error interno al guardar la subred.';
    }
    header('Location: index.php?tab=matriz_ip');
    exit;
}

if ($action === 'delete_subred') {
    require_admin();
    $subred_id = (int) ($_POST['id'] ?? 0);
    try {
        if ($subred_id > 0) {
            $stmt = $db->prepare("DELETE FROM subredes WHERE id = ?");
            $stmt->execute([$subred_id]);
            $_SESSION['flash_success'] = "Subred eliminada de la matriz de direccionamiento.";
        }
    } catch (Throwable $e) {
        error_log('Error delete_subred: ' . $e->getMessage());
        $_SESSION['flash_error'] = 'Ocurrió un error interno al eliminar la subred.';
    }
    header('Location: index.php?tab=matriz_ip');
    exit;
}

// ==========================================
// 9. GESTIÓN DE REDES WI-FI
// ==========================================
if ($action === 'save_wifi' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $wifi_id = !empty($_POST['wifi_id']) ? (int)$_POST['wifi_id'] : null;
    $sucursal_id = !empty($_POST['sucursal_id']) ? (int)$_POST['sucursal_id'] : null;
    $ssid = trim($_POST['ssid'] ?? '');
    $password_wifi = trim($_POST['password_wifi'] ?? '');
    $tipo_red = $_POST['tipo_red'] ?? 'Corporativa / Empleados';
    $frecuencia = $_POST['frecuencia'] ?? 'Dual Band (2.4 / 5 GHz)';
    $seguridad = trim($_POST['seguridad'] ?? 'WPA2-PSK');
    $vlan_id = trim($_POST['vlan_id'] ?? '');
    $ap_asociado = trim($_POST['ap_asociado'] ?? '');
    $estado = $_POST['estado'] ?? 'Activa';
    $notas = trim($_POST['notas'] ?? '');

    if (empty($sucursal_id) || empty($ssid)) {
        $_SESSION['flash_error'] = "Debe seleccionar una Sede/Sucursal e indicar el SSID (Nombre de la Red).";
        header('Location: index.php?tab=wifi');
        exit;
    }

    try {
        if ($wifi_id) {
            // Edición
            if (!empty($password_wifi)) {
                $password_cifrado = Security::encrypt($password_wifi);
                $stmt = $db->prepare("
                    UPDATE redes_wifi SET 
                        sucursal_id = ?, ssid = ?, password_cifrado = ?, tipo_red = ?, 
                        frecuencia = ?, seguridad = ?, vlan_id = ?, ap_asociado = ?, 
                        estado = ?, notas = ?
                    WHERE id = ?
                ");
                $stmt->execute([
                    $sucursal_id, $ssid, $password_cifrado, $tipo_red,
                    $frecuencia, $seguridad, $vlan_id, $ap_asociado,
                    $estado, $notas, $wifi_id
                ]);
            } else {
                $stmt = $db->prepare("
                    UPDATE redes_wifi SET 
                        sucursal_id = ?, ssid = ?, tipo_red = ?, 
                        frecuencia = ?, seguridad = ?, vlan_id = ?, ap_asociado = ?, 
                        estado = ?, notas = ?
                    WHERE id = ?
                ");
                $stmt->execute([
                    $sucursal_id, $ssid, $tipo_red,
                    $frecuencia, $seguridad, $vlan_id, $ap_asociado,
                    $estado, $notas, $wifi_id
                ]);
            }
            $_SESSION['flash_success'] = "Red Wi-Fi <b>" . htmlspecialchars($ssid) . "</b> actualizada correctamente.";
        } else {
            // Nuevo registro
            if (empty($password_wifi)) {
                $_SESSION['flash_error'] = "La contraseña de la red Wi-Fi es obligatoria para un nuevo registro.";
                header('Location: index.php?tab=wifi');
                exit;
            }
            $password_cifrado = Security::encrypt($password_wifi);
            $stmt = $db->prepare("
                INSERT INTO redes_wifi (
                    sucursal_id, ssid, password_cifrado, tipo_red, 
                    frecuencia, seguridad, vlan_id, ap_asociado, 
                    estado, notas
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([
                $sucursal_id, $ssid, $password_cifrado, $tipo_red,
                $frecuencia, $seguridad, $vlan_id, $ap_asociado,
                $estado, $notas
            ]);
            $_SESSION['flash_success'] = "Red Wi-Fi <b>" . htmlspecialchars($ssid) . "</b> registrada exitosamente.";
        }
    } catch (Throwable $e) {
        error_log('Error save_wifi: ' . $e->getMessage());
        $_SESSION['flash_error'] = 'Ocurrió un error interno al guardar la red Wi-Fi.';
    }
    header('Location: index.php?tab=wifi');
    exit;
}

if ($action === 'delete_wifi') {
    require_admin();
    $wifi_id = (int) ($_POST['id'] ?? 0);
    try {
        if ($wifi_id > 0) {
            $stmt = $db->prepare("DELETE FROM redes_wifi WHERE id = ?");
            $stmt->execute([$wifi_id]);
            $_SESSION['flash_success'] = "Red Wi-Fi eliminada correctamente del registro.";
        }
    } catch (Throwable $e) {
        error_log('Error delete_wifi: ' . $e->getMessage());
        $_SESSION['flash_error'] = 'Ocurrió un error interno al eliminar la red Wi-Fi.';
    }
    header('Location: index.php?tab=wifi');
    exit;
}

header('Location: index.php');
exit;
