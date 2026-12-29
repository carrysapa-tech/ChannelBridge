@echo off
setlocal
set "PIDFILE=%~dp0whatsapp-connector\connector.pid"
set "ROOT=%~dp0"
if not exist "%PIDFILE%" (
  echo Connector PID file not found. It may already be stopped.
  exit /b 0
)
powershell -NoProfile -ExecutionPolicy Bypass -Command "$pidFile='%PIDFILE%'; $root='%ROOT%'; $targetProcess=[int](Get-Content -LiteralPath $pidFile -ErrorAction Stop); $running=Get-Process -Id $targetProcess -ErrorAction SilentlyContinue; if(-not $running){ Remove-Item -LiteralPath $pidFile -Force -ErrorAction SilentlyContinue; Write-Output 'Connector is already stopped.'; exit 0 }; $php=Join-Path (Split-Path (Split-Path $root -Parent) -Parent) 'php\php.exe'; if(-not (Test-Path $php)){ Write-Output 'ERROR: PHP is unavailable; refusing to force-stop the connector.'; exit 1 }; & $php (Join-Path $root 'whatsapp-connector\stop.php') 2>$null; if($LASTEXITCODE -ne 0){ Write-Output 'ERROR: Graceful connector shutdown failed; process and session were left untouched.'; exit 1 }; for($i=0;$i -lt 30;$i++){ if(-not (Get-Process -Id $targetProcess -ErrorAction SilentlyContinue)){ Remove-Item -LiteralPath $pidFile -Force -ErrorAction SilentlyContinue; Write-Output 'Connector stopped gracefully. WhatsApp sessions retained.'; exit 0 }; Start-Sleep -Seconds 1 }; Write-Output 'ERROR: Connector did not stop gracefully within 30 seconds; it was not force-killed to protect the WhatsApp browser session.'; exit 1"
exit /b %errorlevel%
