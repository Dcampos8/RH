USE [CHECADOR];
GO
-- Ejecutar con la sincronización en pausa y después de actualizar movil.php.
SET XACT_ABORT ON;
IF DB_NAME() <> N'CHECADOR'
BEGIN
    RAISERROR(N'Selecciona la base CHECADOR.',16,1);
    RETURN;
END;
BEGIN TRANSACTION;
IF OBJECT_ID(N'dbo.rh_punch_history', N'U') IS NULL
BEGIN
    CREATE TABLE dbo.rh_punch_history (
        id bigint PRIMARY KEY, emp_id bigint NULL, punch_time datetime2 NOT NULL,
        emp_pin nvarchar(128), emp_firstname nvarchar(512), emp_lastname nvarchar(512),
        dept_name nvarchar(512), punch_type nvarchar(128), workstate nvarchar(128),
        workcode nvarchar(512), terminal_id bigint, terminal_name nvarchar(512),
        imported bit NOT NULL, archived_utc datetime2 NOT NULL DEFAULT SYSUTCDATETIME()
    );
    CREATE INDEX IX_rh_history_time ON dbo.rh_punch_history(punch_time,id);
END;
IF OBJECT_ID(N'dbo.rh_history_guard', N'TR') IS NULL
    EXEC(N'CREATE TRIGGER dbo.rh_history_guard ON dbo.rh_punch_history
        INSTEAD OF UPDATE, DELETE AS
        BEGIN
            SET NOCOUNT ON;
            RAISERROR(N''El historial de checadas es de solo lectura.'',16,1);
            ROLLBACK TRANSACTION;
        END');

-- El bloqueo impide inserciones entre la carga inicial y la activación del disparador.
DECLARE @capture nvarchar(max) = N'
    INSERT dbo.rh_punch_history
        (id,emp_id,punch_time,emp_pin,emp_firstname,emp_lastname,dept_name,
         punch_type,workstate,workcode,terminal_id,terminal_name,imported)
    SELECT p.id,p.emp_id,p.punch_time,e.emp_pin,e.emp_firstname,e.emp_lastname,
           d.dept_name,p.punch_type,p.workstate,p.workcode,p.terminal_id,t.terminal_name,@imported
    FROM #source
    LEFT JOIN dbo.hr_employee e ON e.id=p.emp_id
    LEFT JOIN dbo.hr_department d ON d.id=e.emp_dept
    LEFT JOIN dbo.att_terminal t ON t.id=p.terminal_id ';
DECLARE @initial nvarchar(max) = REPLACE(@capture,N'#source',N'dbo.att_punches p WITH (TABLOCKX,HOLDLOCK)')
    + N' WHERE NOT EXISTS (SELECT 1 FROM dbo.rh_punch_history h WHERE h.id=p.id)';
EXEC sys.sp_executesql @initial,N'@imported bit',@imported=1;
DECLARE @trigger nvarchar(max) =
    CASE WHEN OBJECT_ID(N'dbo.rh_capture_punch',N'TR') IS NULL THEN N'CREATE' ELSE N'ALTER' END
    + N' TRIGGER dbo.rh_capture_punch ON dbo.att_punches AFTER INSERT AS
        BEGIN SET NOCOUNT ON; DECLARE @imported bit=0; '
    + REPLACE(@capture,N'#source',N'inserted p') + N'; END';
EXEC (@trigger);
COMMIT TRANSACTION;
