<?php
/**
 * Conexión Segura a la Base de Datos con PDO
 * Carga credenciales desde variables de entorno (.env) y configura zona horaria.
 */

require_once __DIR__ . '/env.php';

// Establecer la zona horaria en PHP (América/Managua)
date_default_timezone_set('America/Managua');

// Detección automática de entorno: Local (XAMPP) vs Producción
$http_host = $_SERVER['HTTP_HOST'] ?? '';

$is_local = (
    empty($http_host) ||
    strpos($http_host, 'localhost') !== false ||
    strpos($http_host, '127.0.0.1') !== false ||
    strpos($http_host, '::1') !== false ||
    strpos($http_host, '192.168.') === 0 ||
    strpos($http_host, '10.') === 0
);

if (!defined('IS_LOCAL')) {
    define('IS_LOCAL', $is_local);
}

// En producción, ocultar errores PHP en pantalla y registrar solo en logs
if (!IS_LOCAL) {
    ini_set('display_errors', '0');
    ini_set('display_startup_errors', '0');
}

// Leer credenciales desde .env / variables de entorno (sin secretos quemados en código)
$env_db_host = getenv('DB_HOST');
$env_db_port = getenv('DB_PORT');
$env_db_user = getenv('DB_USER');
$env_db_pass = getenv('DB_PASS');
$env_db_name = getenv('DB_NAME');
$env_base    = getenv('BASE_URL');

if (!defined('DB_HOST'))  define('DB_HOST',  ($env_db_host !== false && $env_db_host !== '') ? $env_db_host : ($is_local ? 'localhost' : ''));
if (!defined('DB_PORT'))  define('DB_PORT',  ($env_db_port !== false && $env_db_port !== '') ? $env_db_port : '3306');
if (!defined('DB_USER'))  define('DB_USER',  ($env_db_user !== false) ? $env_db_user : ($is_local ? 'root' : ''));
if (!defined('DB_PASS'))  define('DB_PASS',  ($env_db_pass !== false) ? $env_db_pass : '');
if (!defined('DB_NAME'))  define('DB_NAME',  ($env_db_name !== false && $env_db_name !== '') ? $env_db_name : ($is_local ? 'gestion_it' : ''));
if (!defined('BASE_URL')) define('BASE_URL', ($env_base !== false && $env_base !== '') ? $env_base : ($is_local ? '/it_software/' : '/'));

class Database {
    private static ?PDO $conexion = null;

    /**
     * Retorna una instancia única de la conexión PDO (Patrón Singleton)
     */
    public static function getConexion(): PDO {
        if (self::$conexion === null) {
            if (DB_HOST === '' || DB_USER === '' || DB_NAME === '') {
                error_log('Error de configuración: faltan variables DB_HOST, DB_USER o DB_NAME en .env.');
                http_response_code(500);
                exit('Servicio temporalmente no disponible. Contacte al administrador de IT.');
            }

            $opciones = [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
                PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci, time_zone = '-06:00'",
            ];

            try {
                $dsn = 'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=utf8mb4';
                self::$conexion = new PDO($dsn, DB_USER, DB_PASS, $opciones);
            } catch (Throwable $e) {
                error_log('Error crítico de conexión MySQL: ' . $e->getMessage());
                http_response_code(503);
                exit('No fue posible conectar con el servicio de base de datos. Contacte al equipo de IT.');
            }
        }
        return self::$conexion;
    }
}
