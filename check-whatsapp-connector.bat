@echo off
powershell -NoProfile -ExecutionPolicy Bypass -Command "try { $health = Invoke-RestMethod -Uri 'http://127.0.0.1:3080/health' -TimeoutSec 3; Write-Output ('Connector: ' + $health.status); exit 0 } catch { Write-Output 'ERROR: Connector is not responding at 127.0.0.1:3080.'; exit 1 }"
exit /b %errorlevel%
