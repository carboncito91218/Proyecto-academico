SELECT pg_advisory_xact_lock(784262);

-- Paso 4: confirmación del líder, fechas por rúbrica, evaluación y cancelación excepcional del proyecto completo.
ALTER TABLE proyectos
 ADD COLUMN cancelado_at timestamptz,
 ADD COLUMN cancelado_por text,
 ADD COLUMN cancelado_motivo text;
ALTER TABLE proyectos ADD CONSTRAINT proyectos_cancelacion_completa CHECK (
 (cancelado_at IS NULL AND cancelado_por IS NULL AND cancelado_motivo IS NULL) OR
 (cancelado_at IS NOT NULL AND cancelado_por IS NOT NULL AND length(btrim(coalesce(cancelado_motivo,''))) > 0)
);

ALTER TABLE proyecto_rubrica
 ADD COLUMN inicio date,
 ADD COLUMN fin date,
 ADD COLUMN evaluada boolean NOT NULL DEFAULT false,
 ADD COLUMN evaluada_por text;
UPDATE proyecto_rubrica pr SET inicio=l.inicio,fin=l.fin
 FROM propuesta_rubrica l WHERE l.propuesta_id=pr.propuesta_id AND l.rubrica_id=pr.rubrica_id;
UPDATE proyecto_rubrica SET evaluada=true,evaluada_por=coalesce(evaluada_por,'sistema') WHERE evaluada_at IS NOT NULL;
ALTER TABLE proyecto_rubrica ADD CONSTRAINT proyecto_rubrica_fechas CHECK (fin IS NULL OR inicio IS NULL OR fin >= inicio);
ALTER TABLE proyecto_rubrica ADD CONSTRAINT proyecto_rubrica_evaluacion CHECK (
 evaluada = (evaluada_at IS NOT NULL) AND (evaluada_at IS NULL) = (evaluada_por IS NULL)
);
-- Regla vigente: un profesor no retira su rúbrica de un proyecto. Solo existe la cancelación del proyecto completo.
ALTER TABLE proyecto_rubrica ADD CONSTRAINT proyecto_rubrica_sin_retiro_unilateral CHECK (cancelada_at IS NULL AND cancelada_por IS NULL);

ALTER TABLE entregables ADD CONSTRAINT entregables_nombre_valido CHECK (length(btrim(nombre)) > 0);
CREATE INDEX entregables_proyecto_rubrica ON entregables(proyecto_id,rubrica_id);

-- Coherencia entre el estado del catálogo y los datos de confirmación y cancelación.
CREATE FUNCTION validar_estado_proyecto() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE codigo_estado text;
BEGIN
 SELECT codigo INTO codigo_estado FROM estados_proyecto WHERE id=NEW.estado_id;
 IF (codigo_estado='CANCELADO') <> (NEW.cancelado_at IS NOT NULL) THEN
  RAISE EXCEPTION 'CANCELADO requiere motivo, autor y fecha de cancelación.' USING ERRCODE='23514';
 END IF;
 IF codigo_estado IN ('EN_EJECUCION','EN_EVALUACION','FINALIZADO') AND NEW.confirmado_at IS NULL THEN
  RAISE EXCEPTION 'El proyecto requiere la confirmación del líder antes de iniciar.' USING ERRCODE='23514';
 END IF;
 RETURN NEW;
END;
$$;
CREATE TRIGGER proyectos_validar_estado
 BEFORE INSERT OR UPDATE ON proyectos
 FOR EACH ROW EXECUTE FUNCTION validar_estado_proyecto();
