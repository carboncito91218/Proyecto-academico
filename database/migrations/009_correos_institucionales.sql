SELECT pg_advisory_xact_lock(784262);

-- Correos institucionales con la forma inicial.apellido.apellido, sin tildes.
UPDATE personas AS p SET correo = v.correo
FROM (VALUES
 ('s1','l.salazar.montes@isur.edu.pe'),
 ('s2','m.rivas.leon@isur.edu.pe'),
 ('s3','v.paredes.soto@isur.edu.pe'),
 ('s4','d.cardenas.ruiz@isur.edu.pe'),
 ('s5','c.torres.vidal@isur.edu.pe'),
 ('s6','a.medina.flores@isur.edu.pe'),
 ('t1','e.vargas.pena@isur.edu.pe'),
 ('t2','j.nunez.ramos@isur.edu.pe'),
 ('t3','s.benavides.gil@isur.edu.pe')
) AS v(id, correo)
WHERE p.id = v.id;
