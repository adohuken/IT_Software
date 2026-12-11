-- ============================================================================
-- Migración 006: Mejoras del Módulo Tareas IT (Prioridad, Categoría, Cierre)
-- ============================================================================

ALTER TABLE `tareas_it`
    ADD COLUMN `prioridad` ENUM('Baja', 'Media', 'Alta', 'Crítica') NOT NULL DEFAULT 'Media' AFTER `descripcion`,
    ADD COLUMN `categoria` VARCHAR(50) NOT NULL DEFAULT 'Soporte' AFTER `prioridad`,
    ADD COLUMN `fecha_completada` DATETIME NULL AFTER `fecha_limite`,
    ADD COLUMN `notas_resolucion` TEXT NULL AFTER `fecha_completada`,
    ADD INDEX `idx_prioridad_tarea` (`prioridad`);
