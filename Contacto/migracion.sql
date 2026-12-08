ALTER TABLE `contacto`
    ADD COLUMN `tipo_consulta` VARCHAR(60) NOT NULL DEFAULT 'Consulta general',
    ADD COLUMN `whatsapp` VARCHAR(30) NULL;
