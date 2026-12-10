@echo off
setlocal

docker.exe --context desktop-linux info --format "{{.ServerVersion}}" >nul 2>&1
if errorlevel 1 (
    echo Starting Docker Desktop...
    docker.exe desktop start --timeout 120
    if errorlevel 1 goto failed
)

echo Starting Stasis Tracker on port 8080...
docker.exe --context desktop-linux compose --project-name stasis-tracker --project-directory "%~dp0.." --file "%~dp0..\compose.yaml" start --wait --wait-timeout 120 postgres backend frontend
if errorlevel 1 goto failed

curl.exe --fail --silent --show-error --noproxy 127.0.0.1 --max-time 10 --output NUL http://127.0.0.1:8080/api/health
if errorlevel 1 goto failed

echo Stasis Tracker is ready at http://127.0.0.1:8080/
start "" "http://127.0.0.1:8080/"
if errorlevel 1 goto failed
exit /b 0

:failed
echo Could not start Stasis Tracker. See the error above.
pause
exit /b 1
