SELECT pg_advisory_xact_lock(784262);

-- Al aprobar, el profesor registra varios entregables de su rúbrica (antes había uno solo en propuesta_rubrica).
CREATE TABLE propuesta_entregables (
 id uuid PRIMARY KEY,
 vinculo_id uuid NOT NULL REFERENCES propuesta_rubrica(id) ON DELETE CASCADE,
 nombre text NOT NULL CHECK (length(btrim(nombre)) > 0),
 fecha date NOT NULL,
 orden smallint NOT NULL CHECK (orden >= 0),
 UNIQUE (vinculo_id, orden)
);
CREATE INDEX propuesta_entregables_vinculo ON propuesta_entregables(vinculo_id);

-- El entregable único existente conserva su id (el del vínculo), que es el mismo que ya usa la tabla entregables del proyecto.
INSERT INTO propuesta_entregables(id,vinculo_id,nombre,fecha,orden)
 SELECT id,id,entregable_nombre,entregable_fecha,0 FROM propuesta_rubrica WHERE entregable_nombre IS NOT NULL;

ALTER TABLE propuesta_rubrica DROP COLUMN entregable_nombre, DROP COLUMN entregable_fecha;
