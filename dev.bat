@echo off
start "MoM - Server" cmd /k php artisan serve
start "MoM - Queue Worker" cmd /k php artisan queue:work --tries=2 --timeout=1800
