USE [CHECADOR];
GO
IF OBJECT_ID(N'dbo.rh_employee_whatsapp', N'U') IS NULL
BEGIN
    CREATE TABLE dbo.rh_employee_whatsapp (
        id INT NOT NULL CONSTRAINT PK_rh_employee_whatsapp PRIMARY KEY,
        message_template NVARCHAR(2000) NULL,
        CONSTRAINT CK_rh_employee_whatsapp_singleton CHECK (id = 1)
    );
END;
GO
IF NOT EXISTS (SELECT 1 FROM dbo.rh_employee_whatsapp WHERE id = 1)
    INSERT INTO dbo.rh_employee_whatsapp (id) VALUES (1);
GO
