@echo off
setlocal EnableExtensions EnableDelayedExpansion
cd /d "%~dp0"

set "PHP_PATH=%LOCALAPPDATA%\Programs\THLTW-PHP\8.3\php.exe"
if not exist "!PHP_PATH!" set "PHP_PATH="

if not defined PHP_PATH (
    for /f "delims=" %%P in ('where php 2^>nul') do (
        if not defined PHP_PATH (
            "%%P" -v >nul 2>nul
            if not errorlevel 1 set "PHP_PATH=%%P"
        )
    )
)

if not defined PHP_PATH (
    echo Khong tim thay PHP hoat dong. Hay cai PHP 8.3 tro len va mo lai terminal.
    pause
    exit /b 1
)

for %%D in ("!PHP_PATH!") do set "PATH=%%~dpD;%PATH%"

if not exist "vendor\autoload.php" (
    echo Thieu thu vien Laravel. Dang cai bang Composer...
    set "COMPOSER_PATH=composer"
    where composer >nul 2>nul
    if errorlevel 1 (
        if exist "%USERPROFILE%\.config\herd-lite\bin\composer.bat" (
            set "COMPOSER_PATH=%USERPROFILE%\.config\herd-lite\bin\composer.bat"
        ) else (
            echo Khong tim thay Composer. Hay cai Composer hoac Laravel Herd roi mo lai terminal.
            pause
            exit /b 1
        )
    )
    call "!COMPOSER_PATH!" install
    if errorlevel 1 (
        echo Cai dat that bai. Hay kiem tra Composer va ket noi mang.
        pause
        exit /b 1
    )
)

if not exist "database\database.sqlite" type nul > "database\database.sqlite"
call "!PHP_PATH!" artisan migrate --force
if errorlevel 1 (
    echo Khoi tao co so du lieu that bai.
    pause
    exit /b 1
)

echo.
echo PartyVerse dang chay tai http://127.0.0.1:8000
echo Nhan Ctrl+C de dung may chu.
call "!PHP_PATH!" artisan serve --host=127.0.0.1 --port=8000
pause
