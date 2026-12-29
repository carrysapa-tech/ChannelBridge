@echo off
setlocal
set "PIDFILE=%~dp0facebook-connector\connector.pid"
if not exist "%PIDFILE%" (
  echo Facebook connector PID file not found. It may already be stopped.
  exit /b 0
)

powershell -NoProfile -ExecutionPolicy Bypass -Command "$pidFile='%PIDFILE%'; $targetProcess=[int](Get-Content -LiteralPath $pidFile -ErrorAction Stop); $running=Get-Process -Id $targetProcess -ErrorAction SilentlyContinue; if(-not $running){ Remove-Item -LiteralPath $pidFile -Force -ErrorAction SilentlyContinue; Write-Output 'Facebook connector is already stopped.'; exit 0 }; Stop-Process -Id $targetProcess -ErrorAction SilentlyContinue; for($i=0;$i -lt 15;$i++){ if(-not (Get-Process -Id $targetProcess -ErrorAction SilentlyContinue)){ Remove-Item -LiteralPath $pidFile -Force -ErrorAction SilentlyContinue; Write-Output 'Facebook connector stopped.'; exit 0 }; Start-Sleep -Seconds 1 }; Write-Output 'ERROR: Facebook connector did not stop within 15 seconds.'; exit 1"
exit /b %errorlevel%
