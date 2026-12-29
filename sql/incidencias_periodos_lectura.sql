USE [ctTRANSPORTES_VAL2];
GO
GRANT SELECT ON OBJECT::dbo.nom10001 (idempleado,codigoempleado,nombre,apellidopaterno,apellidomaterno) TO [readonly];
GRANT SELECT ON OBJECT::dbo.nom10010 (idmovtodyh,idperiodo,idempleado,idtipoincidencia,idtarjetaincapacidad,idtcontrolvacaciones,fecha,valor) TO [readonly];
GRANT SELECT ON OBJECT::dbo.nom10022 (idtipoincidencia,descripcion,mnemonico) TO [readonly];
GO
USE [ctTV1];
GO
GRANT SELECT ON OBJECT::dbo.nom10001 (idempleado,codigoempleado,nombre,apellidopaterno,apellidomaterno) TO [readonly];
GRANT SELECT ON OBJECT::dbo.nom10010 (idmovtodyh,idperiodo,idempleado,idtipoincidencia,idtarjetaincapacidad,idtcontrolvacaciones,fecha,valor) TO [readonly];
GRANT SELECT ON OBJECT::dbo.nom10022 (idtipoincidencia,descripcion,mnemonico) TO [readonly];
GO
