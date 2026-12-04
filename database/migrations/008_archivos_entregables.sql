SELECT pg_advisory_xact_lock(784262);

-- Archivos que el equipo entrega en cada entregable. Se guardan en la base y no se borran en cascada:
-- un entregable con archivos no puede eliminarse.
CREATE TABLE entregable_archivos (
 id uuid PRIMARY KEY,
 entregable_id uuid NOT NULL REFERENCES entregables(id),
 nombre text NOT NULL CHECK (length(btrim(nombre)) > 0 AND length(nombre) <= 255),
 tamano integer NOT NULL CHECK (tamano > 0),
 contenido bytea NOT NULL,
 subido_por text NOT NULL,
 subido_at timestamptz NOT NULL DEFAULT now(),
 CHECK (octet_length(contenido) = tamano)
);
CREATE INDEX entregable_archivos_entregable ON entregable_archivos(entregable_id);
