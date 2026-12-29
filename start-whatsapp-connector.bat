@echo off
setlocal
set "ROOT=%~dp0"
set "CONNECTOR=%ROOT%whatsapp-connector"
set "AUTH=%ROOT%storage\whatsapp-auth"
cd /d "%CONNECTOR%"

where node >nul 2>nul
if errorlevel 1 (
  echo ERROR: Node.js 22.16 or newer is not installed or is not on PATH.
  echo Install Node.js 22.16 or newer, open a new terminal, and try again.
  exit /b 1
)
node -e "let [major,minor]=process.versions.node.split('.').map(Number);process.exit(major>22||(major===22&&minor>=16)?0:1)"
if errorlevel 1 (
  echo ERROR: Node.js 22.16 or newer is required for SQLite session storage.
  exit /b 1
)
if not exist ".env" (
  echo ERROR: whatsapp-connector\.env is missing.
  echo Copy .env.example to .env and configure its secret to match config.php.
  exit /b 1
)
if not exist "node_modules\@whiskeysockets\baileys" (
  echo ERROR: Connector dependencies are missing.
  echo Run: npm ci
  exit /b 1
)
if not exist "node_modules\whatsapp-web.js" (
  echo ERROR: Connector dependencies are missing.
  echo Run: npm ci
  exit /b 1
)
if not exist "%AUTH%" mkdir "%AUTH%"
if not exist "logs" mkdir "logs"
icacls "%AUTH%" /inheritance:r /grant:r "%USERNAME%:(OI)(CI)F" "SYSTEM:(OI)(CI)F" >nul
if errorlevel 1 echo WARNING: Could not restrict session-folder permissions; check the folder ACL manually.

if exist "connector.pid" (
  call "%ROOT%check-whatsapp-connector.bat" >nul 2>nul
  if not errorlevel 1 (
    echo WhatsApp connector is already running.
    exit /b 0
  )
  powershell -NoProfile -ExecutionPolicy Bypass -Command "$pidFile='%CONNECTOR%\connector.pid'; $target=[int](Get-Content -LiteralPath $pidFile -ErrorAction Stop); if(Get-Process -Id $target -ErrorAction SilentlyContinue){ Write-Output 'ERROR: Connector process is still running but not responding; refusing to start a second instance.'; exit 1 }; Remove-Item -LiteralPath $pidFile -Force -ErrorAction Stop; Write-Output 'Removed stale connector PID file.'"
  if errorlevel 1 exit /b 1
)

powershell -NoProfile -ExecutionPolicy Bypass -Command "$node=(Get-Command node -ErrorAction Stop).Source; Start-Process -FilePath $node -ArgumentList 'src/server.js' -WorkingDirectory '%CONNECTOR%' -WindowStyle Hidden -RedirectStandardOutput '%CONNECTOR%\logs\console.log' -RedirectStandardError '%CONNECTOR%\logs\console-error.log' | Out-Null"
if errorlevel 1 (
  echo ERROR: Could not start the Node.js connector. Check Node.js and the connector logs.
  exit /b 1
)
powershell -NoProfile -ExecutionPolicy Bypass -Command "$ready=$false; for($i=0;$i -lt 15;$i++){ try { $health=Invoke-RestMethod -Uri 'http://127.0.0.1:3080/health' -TimeoutSec 2; Write-Output ('Connector: ' + $health.status); exit 0 } catch { Start-Sleep -Seconds 1 } }; Write-Output 'ERROR: Connector did not become ready within 15 seconds.'; exit 1"
if errorlevel 1 (
  echo ERROR: Connector process did not become ready. Check whatsapp-connector\logs\console-error.log.
  exit /b 1
)
call "%ROOT%check-whatsapp-connector.bat"
exit /b %errorlevel%
