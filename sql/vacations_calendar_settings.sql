USE [CHECADOR];
GO
IF OBJECT_ID(N'dbo.rh_vacation_calendar_settings', N'U') IS NULL
BEGIN
    CREATE TABLE dbo.rh_vacation_calendar_settings (
        id tinyint NOT NULL PRIMARY KEY CHECK(id=1),
        omit_weekdays tinyint NOT NULL CHECK(omit_weekdays BETWEEN 0 AND 126),
        use_lft bit NOT NULL,
        use_internal bit NOT NULL
    );
    INSERT INTO dbo.rh_vacation_calendar_settings VALUES (1,64,1,0);
END;
GO
