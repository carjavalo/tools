-- ============================================================================
--  Herramientas - Seguimiento: nombre e IP local del equipo
--  Equivalente exacto de las 2 migraciones nuevas, para aplicar en phpMyAdmin
--  cuando no se pueda ejecutar "php artisan migrate" en el servidor (cPanel).
--
--  Migraciones que reemplaza:
--    2026_12_28_000001_add_equipo_to_auditoria_table
--    2026_12_29_000001_create_equipos_table
--
--  OJO: aplíquelo ANTES de subir el código. Sin las columnas, la aplicación
--  sigue funcionando pero deja de guardar el seguimiento (solo queda un aviso
--  en el log).
--
--  CÓMO APLICARLO:
--    1. Copia de seguridad de la base.
--    2. phpMyAdmin > base (uoxclxvl_tools) > pestaña SQL > pegue y ejecute.
--    3. Si el PASO 1 responde "Duplicate column name", las columnas ya
--       existían: ejecute el script desde el PASO 2.
-- ============================================================================


-- PASO 1 -- Nombre e IP local del equipo en cada registro.

ALTER TABLE `auditoria`
  ADD COLUMN `equipo` varchar(100) NULL DEFAULT NULL AFTER `ip`,
  ADD COLUMN `ip_local` varchar(45) NULL DEFAULT NULL AFTER `ip`;


-- PASO 2 -- Equipos identificados con el script de equipo_seguimiento.

CREATE TABLE IF NOT EXISTS `equipos` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `token_hash` char(64) NOT NULL,
  `nombre` varchar(100) NOT NULL,
  `ip_local` varchar(45) NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `equipos_token_hash_unique` (`token_hash`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- PASO 3 -- Registrar las migraciones como ya aplicadas.

SET @lote := (SELECT IFNULL(MAX(`batch`), 0) + 1 FROM `migrations`);

INSERT INTO `migrations` (`migration`, `batch`)
SELECT '2026_12_28_000001_add_equipo_to_auditoria_table', @lote
WHERE NOT EXISTS (
  SELECT 1 FROM (SELECT `migration` FROM `migrations`) AS m
  WHERE m.`migration` = '2026_12_28_000001_add_equipo_to_auditoria_table'
);

INSERT INTO `migrations` (`migration`, `batch`)
SELECT '2026_12_29_000001_create_equipos_table', @lote
WHERE NOT EXISTS (
  SELECT 1 FROM (SELECT `migration` FROM `migrations`) AS m
  WHERE m.`migration` = '2026_12_29_000001_create_equipos_table'
);


-- PASO 4 -- Verificación: deben aparecer ip, ip_local y equipo.

SHOW COLUMNS FROM `auditoria` WHERE `Field` IN ('ip', 'ip_local', 'equipo');
