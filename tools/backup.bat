@echo off
rem Daily database backup for XAMPP on Windows
set BACKUP_DIR=C:\ctu_backups
set MYSQLDUMP=C:\xampp\mysql\bin\mysqldump.exe

if not exist "%BACKUP_DIR%" mkdir "%BACKUP_DIR%"

for /f %%i in ('powershell -NoProfile -Command "Get-Date -Format yyyy-MM-dd_HHmm"') do set STAMP=%%i

"%MYSQLDUMP%" -u root --single-transaction --result-file="%BACKUP_DIR%\ctu_%STAMP%.sql" ctu_eventattendance

if errorlevel 1 (
    echo %STAMP% Backup FAILED >> "%BACKUP_DIR%\backup.log"
    del "%BACKUP_DIR%\ctu_%STAMP%.sql" 2>nul
    exit /b 1
)

echo %STAMP% Backup OK >> "%BACKUP_DIR%\backup.log"

rem Delete backups older than 30 days
forfiles /p "%BACKUP_DIR%" /m ctu_*.sql /d -30 /c "cmd /c del @path" 2>nul
exit /b 0