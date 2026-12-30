-- ============================================================================
-- Busca un radicado en particular y muestra toda su información.
-- Solo consulta: no modifica ni borra nada.
--
-- CÓMO USARLO: en phpMyAdmin selecciona la base (tools, o uoxclxvl_tools en
-- cPanel), abre la pestaña SQL, pega este contenido, cambia el número de la
-- línea siguiente y ejecuta TODO junto. Salen seis resultados, uno por sección.
--
-- Trae radicados de las dos sedes y también los desactivados, que en la
-- aplicación no aparecen (ver las columnas Situación y Motivo desactivación).
-- ============================================================================

SET @radicado = 92;   -- <<< CAMBIA AQUÍ el número del radicado (sin comillas)


-- 1. Datos generales del radicado y del paciente
SELECT
    r.codrad                                              AS `Radicado`,
    IF(r.desactivado_en IS NULL, 'Activo', 'Desactivado') AS `Situación`,
    r.sede                                                AS `Sede`,
    r.ambito                                              AS `Ámbito`,
    IF(r.consec_hosp IS NULL, NULL, CONCAT(r.consec_hosp, 'H')) AS `Consecutivo hospitalario`,
    r.created_at                                          AS `Fecha de radicación`,
    (SELECT u.tipo_Docu FROM users u WHERE u.Numero_D = r.Ndocumento ORDER BY u.id LIMIT 1) AS `Tipo documento`,
    r.Ndocumento                                          AS `Documento`,
    (SELECT CONCAT_WS(' ', u.name, u.Apellido1, u.apellido2) FROM users u WHERE u.Numero_D = r.Ndocumento ORDER BY u.id LIMIT 1) AS `Paciente`,
    (SELECT CONCAT_WS(' / ', NULLIF(u.Telefono1, ''), NULLIF(u.telefono2, '')) FROM users u WHERE u.Numero_D = r.Ndocumento ORDER BY u.id LIMIT 1) AS `Teléfonos`,
    (SELECT u.Eps FROM users u WHERE u.Numero_D = r.Ndocumento ORDER BY u.id LIMIT 1) AS `EPS`,
    COALESCE((SELECT c.nombre FROM convenio c WHERE c.nit_Convenio = r.convenio ORDER BY c.id LIMIT 1), r.convenio) AS `Convenio`,
    (SELECT s.nombre FROM serasignado s WHERE s.codigo = r.codservicio) AS `Servicio asignado`,
    COALESCE((SELECT e.Nombre FROM especialidad e WHERE e.espcodser = r.Codesp ORDER BY e.id LIMIT 1), r.Codesp) AS `Especialidad`,
    COALESCE((SELECT se.Nombre FROM subespecialidad se WHERE se.cod_SubEspecialidad = r.codsubesp ORDER BY se.id LIMIT 1), r.codsubesp) AS `Subespecialidad`,
    (SELECT CONCAT_WS(' ', m.name, m.Apellido1, m.apellido2) FROM users m WHERE m.id = r.codMed) AS `Especialista`,
    (SELECT er.Nombre FROM EstRadicado er WHERE er.id = r.estRad) AS `Estado actual`,
    (SELECT es.Nombre FROM EstRadisecundario es WHERE es.id = r.codestsecundario) AS `Estado secundario`,
    (SELECT mo.Nombre FROM motivo mo WHERE mo.id = r.estcod) AS `Motivo`,
    r.fentregapro                                         AS `Entrega al servicio`,
    r.fecreci                                             AS `Recibido por el servicio`,
    r.fecAutorizacion                                     AS `Fecha autorización`,
    r.fechavenautorizacion                                AS `Vence autorización`,
    r.venc_anestesia                                      AS `Vence anestesia`,
    IF(r.copago = 1, 'Sí', 'No')                          AS `Copago`,
    r.valor_copago                                        AS `Valor copago`,
    IF(r.maos = 1, 'Sí', 'No')                            AS `MAOS`,
    r.paquete                                             AS `Paquete (PDF)`,
    r.ObservacionTFX                                      AS `Observaciones TFX`,
    r.ObservacionCCX                                      AS `Observaciones CCX`,
    r.obs_revision_hemo                                   AS `Observaciones Hemodinamia`,
    r.desactivado_en                                      AS `Desactivado el`,
    r.desactivado_motivo                                  AS `Motivo desactivación`
FROM RadicarCaso r
WHERE r.codrad = @radicado;


-- 2. Procedimientos (CUPS) y autorizaciones
SELECT
    c.CodCupsHuv     AS `CUPS HUV`,
    c.CodCupsHo      AS `CUPS homólogo`,
    c.Nombre         AS `Procedimiento`,
    a.N_Autorizacion AS `N.º autorización`
FROM cuvsAnezados a
LEFT JOIN cups c ON c.id = a.cusv_id
WHERE a.codRadicado = @radicado
ORDER BY a.id;


-- 3. Seguimientos
SELECT
    s.created_at     AS `Fecha`,
    es.Nombre        AS `Estado secundario`,
    mo.Nombre        AS `Motivo`,
    s.fecreci        AS `Recibido por el servicio`,
    s.venc_anestesia AS `Vence anestesia`,
    s.ObservacionCCX AS `Observaciones CCX`,
    CONCAT_WS(' ', u.name, u.Apellido1) AS `Usuario`
FROM seguimiento_caso s
LEFT JOIN EstRadisecundario es ON es.id = s.codestsecundario
LEFT JOIN motivo mo ON mo.id = s.estcod
LEFT JOIN users u ON u.id = s.user_id
WHERE s.codrad = @radicado
ORDER BY s.id;


-- 4. Programaciones de cirugía
SELECT
    p.fecha_programacion AS `Fecha programada`,
    es.Nombre            AS `Estado`,
    CONCAT_WS(' ', m.name, m.Apellido1, m.apellido2) AS `Especialista`,
    q.nombre             AS `Quirófano`,
    p.observaciones_prg  AS `Observaciones`,
    CONCAT_WS(' ', u.name, u.Apellido1) AS `Programó`,
    p.created_at         AS `Registrado el`
FROM programacion_caso p
LEFT JOIN EstRadisecundario es ON es.id = p.codestsecundario
LEFT JOIN users m ON m.id = p.especialista_medico_id
LEFT JOIN quirofanoQx q ON q.id = p.quirofano_id
LEFT JOIN users u ON u.id = p.user_id
WHERE p.codrad = @radicado
ORDER BY p.fecha_programacion;


-- 5. Cotizaciones
SELECT
    co.fecha_cotizacion AS `Fecha`,
    co.tercero          AS `Tercero`,
    co.valor            AS `Valor`,
    COALESCE(er.Nombre, co.estado) AS `Estado`,
    co.observacion      AS `Observación`,
    co.adjunto          AS `Adjunto (PDF)`,
    CONCAT_WS(' ', u.name, u.Apellido1) AS `Usuario`
FROM cotizacion_caso co
LEFT JOIN EstRadicado er ON er.id = co.estado
LEFT JOIN users u ON u.id = co.user_id
WHERE co.codrad = @radicado
ORDER BY co.id;


-- 6. Bitácora: quién cambió qué y cuándo
SELECT
    t.created_at AS `Fecha`,
    CONCAT_WS(' ', u.name, u.Apellido1) AS `Usuario`,
    t.evento     AS `Evento`,
    t.etiqueta   AS `Campo`,
    t.anterior   AS `Antes`,
    t.nuevo      AS `Después`
FROM trazabilidad_caso t
LEFT JOIN users u ON u.id = t.user_id
WHERE t.codrad = @radicado
ORDER BY t.id;


-- ----------------------------------------------------------------------------
-- ¿No sabes el número? Ejecuta solo esta consulta, sin los dos guiones del
-- comienzo de cada línea, con la cédula del paciente para ver sus radicados:
--
-- SELECT r.codrad, r.created_at, r.sede, er.Nombre AS estado, r.desactivado_en
-- FROM RadicarCaso r
-- LEFT JOIN EstRadicado er ON er.id = r.estRad
-- WHERE r.Ndocumento = '123456789'
-- ORDER BY r.codrad DESC;
-- ----------------------------------------------------------------------------
