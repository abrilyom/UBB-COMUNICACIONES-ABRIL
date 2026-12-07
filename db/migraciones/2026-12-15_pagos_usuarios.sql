-- Usuarios propios de UBB Pagos (inicio de sesión con usuario y contraseña).
--
-- Desde esta migración Pagos ya no usa el pase SSO de la plataforma: cada
-- persona entra con su usuario de esta tabla. Roles:
--   ADMINISTRADOR  todo, y además administra los usuarios.
--   OPERADOR       registra y cancela pagos.
--   CONSULTA       solo ve.
--
-- Los id empiezan en 1000 para no confundirlos con los id_usuario de la
-- plataforma que ya quedaron guardados en pagos.id_usuario_registro y en
-- pagos_cancelaciones.id_usuario (de cuando se entraba con el pase SSO).
--
-- Solo crea una tabla; no cambia ninguna fila. El primer administrador se
-- crea con scripts/usuarios.php (ver docs/automatizacion.md o el script).
--
--   mariadb ubb_pagos_pruebas < 2026-12-15_pagos_usuarios.sql
--   mariadb ubb_pagos < 2026-12-15_pagos_usuarios.sql

CREATE TABLE IF NOT EXISTS pagos_usuarios (
    id_usuario INT UNSIGNED NOT NULL AUTO_INCREMENT,
    usuario VARCHAR(40) NOT NULL COMMENT 'Nombre para entrar (minúsculas, sin espacios)',
    nombre VARCHAR(120) NOT NULL COMMENT 'Nombre completo que se muestra y queda en los pagos',
    correo VARCHAR(150) NULL,
    rol ENUM('ADMINISTRADOR', 'OPERADOR', 'CONSULTA') NOT NULL DEFAULT 'OPERADOR',
    contrasena_hash VARCHAR(255) NOT NULL COMMENT 'password_hash() de PHP; nunca la contraseña',
    debe_cambiar TINYINT(1) NOT NULL DEFAULT 1 COMMENT '1 = contraseña temporal: la cambia al entrar',
    activo TINYINT(1) NOT NULL DEFAULT 1,
    intentos_fallidos TINYINT UNSIGNED NOT NULL DEFAULT 0,
    bloqueado_hasta DATETIME NULL COMMENT 'Tras 5 intentos fallidos, 15 minutos sin poder entrar',
    ultimo_acceso DATETIME NULL,
    creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    actualizado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id_usuario),
    UNIQUE KEY uk_pagos_usuarios_usuario (usuario)
) ENGINE=InnoDB AUTO_INCREMENT=1000 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
