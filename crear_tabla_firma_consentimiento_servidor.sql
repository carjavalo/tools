-- ============================================================================
--  Herramientas - Firma del consentimiento informado (Ver programados)
--  Equivalente exacto de la migración nueva, para aplicar en phpMyAdmin cuando
--  no se pueda ejecutar "php artisan migrate" en el servidor.
--
--  Migración que reemplaza:
--    2026_11_25_000001_create_firma_consentimiento_table
--
--  POR QUÉ: en las grillas "Ver programados" (cirugía, Hemodinamia, Cirugía
--  Cardio Vascular y Endoscopia) se agregaron, entre las columnas Paquete y
--  Cotización, las columnas Firma Anestesia y Firma Prof. Cada una muestra un
--  QR; el anestesiólogo o el profesional lo escanea con su celular, escribe su
--  nombre y documento, firma con el dedo y esa firma se estampa dentro del
--  paquete PDF, en la página del consentimiento que le corresponde. Esta tabla
--  lleva el control de esos turnos de firma y de lo que quedó firmado, para no
--  tener que imprimir el consentimiento en papel.
--
--  Es seguro ejecutarlo más de una vez: no borra ni modifica nada existente.
--  Seleccione primero la base de datos (uoxclxvl_tools) y pegue todo el
--  contenido en la pestaña SQL.
-- ============================================================================


-- PASO 1 -- Turnos de firma. Una fila por cada vez que se pide una firma, con
-- el token del enlace del QR, quién firmó y dónde quedó estampada. Sin llave
-- foránea a RadicarCaso, igual que programacion_caso: se relaciona por
-- `codrad`.
--
-- Qué guarda cada campo que no se explica solo:
--   tipo ............ 'anestesia' (anestesiólogo responsable del procedimiento
--                     anestésico) o 'profesional' (personal de salud que
--                     realiza el procedimiento).
--   token ........... secreto de 64 caracteres del enlace que abre el QR. Es
--                     lo único que autoriza a firmar, porque quien firma no
--                     tiene usuario en la aplicación; por eso va único.
--   estado .......... 'pendiente' (el QR está vigente), 'firmada' o
--                     'reemplazada' (la dejó atrás una firma posterior).
--   estampada_at .... cuándo entró la firma al PDF. Va aparte de firmado_at
--                     porque son dos momentos: el profesional firma desde su
--                     celular y el documento lo rehace enseguida la pantalla
--                     que mostró el QR. Entre lo uno y lo otro la firma está
--                     dada pero todavía no está dentro del paquete.
--   origen_pagina ... 'texto' si la página del consentimiento se encontró
--                     leyendo el PDF, 'manual' si la señaló el usuario sobre
--                     la imagen (consentimientos escaneados).
--   ubicaciones ..... dónde están, dentro del paquete, los dos bloques de
--                     firma. Se guarda porque solo se puede leer del PDF
--                     original: al estampar la primera firma el paquete se
--                     reescribe y esas coordenadas ya no se pueden releer.
--   paquete_anterior / paquete_resultante .... sobre qué PDF se estampó y cuál
--                     resultó. Es la trazabilidad de lo que se firmó, y lo que
--                     permite rehacer el paquete desde el original cuando
--                     alguien vuelve a firmar.

CREATE TABLE IF NOT EXISTS `firma_consentimiento` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `codrad` bigint(20) unsigned NOT NULL,
  `programacion_id` bigint(20) unsigned DEFAULT NULL,
  `tipo` varchar(20) NOT NULL,
  `token` varchar(64) NOT NULL,
  `expira_at` datetime DEFAULT NULL,
  `estado` varchar(20) NOT NULL DEFAULT 'pendiente',
  `nombre` varchar(160) DEFAULT NULL,
  `documento` varchar(40) DEFAULT NULL,
  `firma_imagen` varchar(255) DEFAULT NULL,
  `pagina` smallint(5) unsigned DEFAULT NULL,
  `origen_pagina` varchar(10) DEFAULT NULL,
  `pagina_manual` smallint(5) unsigned DEFAULT NULL,
  -- Se declara como `json` y no como el longtext con CHECK que muestra un
  -- SHOW CREATE TABLE de MariaDB: `json` es lo que escribe la migración y lo
  -- entienden tanto MySQL como MariaDB, que lo convierte sola a esa forma.
  `ubicaciones` json DEFAULT NULL,
  `paquete_anterior` varchar(255) DEFAULT NULL,
  `paquete_resultante` varchar(255) DEFAULT NULL,
  `firmado_at` datetime DEFAULT NULL,
  `firmado_ip` varchar(45) DEFAULT NULL,
  `firmado_agente` varchar(255) DEFAULT NULL,
  `estampada_at` datetime DEFAULT NULL,
  `user_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `firma_consentimiento_token_unique` (`token`),
  KEY `firma_consentimiento_codrad_tipo_index` (`codrad`,`tipo`),
  KEY `firma_consentimiento_programacion_id_index` (`programacion_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- PASO 2 -- Registrar la migración como ya aplicada.
-- Sin esto, un "php artisan migrate" futuro intentará crear la tabla otra vez
-- y fallará. El NOT EXISTS evita duplicar la fila si el script se ejecuta dos
-- veces.

SET @lote := (SELECT IFNULL(MAX(`batch`), 0) + 1 FROM `migrations`);

INSERT INTO `migrations` (`migration`, `batch`)
SELECT '2026_11_25_000001_create_firma_consentimiento_table', @lote
WHERE NOT EXISTS (
  SELECT 1 FROM (SELECT `migration` FROM `migrations`) AS m
  WHERE m.`migration` = '2026_11_25_000001_create_firma_consentimiento_table'
);


-- PASO 3 -- Verificación.
--
-- Es UNA sola consulta a propósito: phpMyAdmin vuelve a ejecutar la última
-- sentencia del script para paginarla, así que no se usa information_schema
-- (repetirla apuntaría ahí y fallaría). La existencia de la tabla se comprueba
-- leyéndola directamente. Debe devolver 0 filas y ningún error.

SELECT `id`, `codrad`, `tipo`, `estado`, `nombre`, `documento`, `pagina`, `firmado_at`
FROM `firma_consentimiento`
ORDER BY `id` DESC
LIMIT 20;
