@echo off
setlocal
set DB_QUEUE_RETRY_AFTER=7300
start "MoM - Server" cmd /k php artisan serve
start "MoM - Queue Worker" cmd /k php artisan queue:work database --queue=transcribe,generate --tries=2 --timeout=7200
