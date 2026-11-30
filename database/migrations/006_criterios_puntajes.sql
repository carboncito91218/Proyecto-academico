SELECT pg_advisory_xact_lock(784262);
ALTER TABLE competencias RENAME TO criterios;
ALTER TABLE criterios RENAME COLUMN texto TO nombre;
ALTER TABLE criterios ADD COLUMN descripcion text;
ALTER TABLE criterios ADD COLUMN puntaje_maximo numeric(5,3)
 CHECK (puntaje_maximo > 0 AND puntaje_maximo <= 20);
ALTER TABLE verificaciones_competencia RENAME TO verificaciones_criterio;
ALTER TABLE verificaciones_criterio RENAME COLUMN competencia_id TO criterio_id;

-- PostgreSQL conserva las relaciones al renombrar. Actualizar también sus nombres.
DO $$
DECLARE item record;
BEGIN
 FOR item IN SELECT conrelid::regclass AS tabla,conname FROM pg_constraint
  WHERE conrelid IN ('criterios'::regclass,'verificaciones_criterio'::regclass)
    AND conname LIKE '%competen%'
 LOOP
  EXECUTE format('ALTER TABLE %s RENAME CONSTRAINT %I TO %I',item.tabla,item.conname,
   replace(replace(replace(item.conname,'competencias','criterios'),'competencia','criterio'),'texto','nombre'));
 END LOOP;
END $$;

-- Solo importar JSON si cada nombre tiene una correspondencia única con un ID.
-- Ante ambigüedad, conservar íntegra la fuente y las asociaciones existentes.
DO $$
DECLARE r record; source jsonb; row_data jsonb; score numeric; total numeric;
 valid boolean; existing_count integer;
BEGIN
 FOR r IN SELECT id,descripcion,profesor_id,version FROM rubricas LOOP
  BEGIN source := r.descripcion::jsonb;
  EXCEPTION WHEN invalid_text_representation THEN CONTINUE;
  END;
  IF jsonb_typeof(source) <> 'object' OR coalesce(source->>'scale','') NOT IN ('points','percent')
    OR jsonb_typeof(source->'rows') IS DISTINCT FROM 'array' THEN CONTINUE; END IF;
  SELECT count(*) INTO existing_count FROM criterios WHERE rubrica_id=r.id;
  valid := existing_count > 0 AND existing_count=jsonb_array_length(source->'rows');
  total := 0;
  IF valid THEN
   FOR row_data IN SELECT value FROM jsonb_array_elements(source->'rows') LOOP
    IF jsonb_typeof(row_data->'name') IS DISTINCT FROM 'string'
      OR jsonb_typeof(row_data->'description') IS DISTINCT FROM 'string'
      OR length(btrim(row_data->>'name'))=0 OR length(btrim(row_data->>'description'))=0
      OR jsonb_typeof(row_data->'weight') IS DISTINCT FROM 'number' THEN valid:=false; EXIT; END IF;
    IF (SELECT count(*) FROM criterios WHERE rubrica_id=r.id AND nombre=row_data->>'name')<>1
      OR (SELECT count(*) FROM jsonb_array_elements(source->'rows') x WHERE x->>'name'=row_data->>'name')<>1
      THEN valid:=false; EXIT; END IF;
    score := (row_data->>'weight')::numeric;
    IF source->>'scale'='percent' THEN score:=round(score*20/100,3); END IF;
    IF score<=0 OR score>20 OR score<>round(score,3) THEN valid:=false; EXIT; END IF;
    total:=total+score;
   END LOOP;
  END IF;
  IF NOT valid OR total>20 THEN
   RAISE NOTICE 'Rúbrica %: JSON ambiguo o inválido; se conserva la fuente y los IDs sin asignar pesos.',r.id;
   CONTINUE;
  END IF;
  INSERT INTO historial(id,entidad,entidad_id,autor_id,version,accion,datos)
   VALUES (md5('006_criterios|'||r.id::text)::uuid,'rubrica',r.id,r.profesor_id,r.version,
    'MIGRACION_CRITERIOS',jsonb_build_object('descripcion_original',r.descripcion));
  FOR row_data IN SELECT value FROM jsonb_array_elements(source->'rows') LOOP
   score:=(row_data->>'weight')::numeric;
   IF source->>'scale'='percent' THEN score:=round(score*20/100,3); END IF;
   UPDATE criterios SET descripcion=row_data->>'description',puntaje_maximo=score
    WHERE rubrica_id=r.id AND nombre=row_data->>'name';
  END LOOP;
  UPDATE rubricas SET descripcion='' WHERE id=r.id;
 END LOOP;
END $$;
