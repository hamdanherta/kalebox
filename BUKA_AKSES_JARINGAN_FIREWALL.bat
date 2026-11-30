@echo off
title BUKA AKSES FIREWALL KALEBOX
color 0a

echo ======================================================================
echo       MEMBUKA IZIN PORT KALEBOX DI WINDOWS DEFENDER FIREWALL
echo ======================================================================
echo.
echo Script ini akan membuka port 5173, 5174, dan 8000 di PC Server ini
echo agar PC lain (seperti PC Admin Windows 8.1) dan HP di toko
echo bisa membuka aplikasi web tanpa terblokir (ERR_CONNECTION_TIMED_OUT).
echo.

REM Cek apakah dijalankan sebagai Administrator
net session >nul 2>&1
if %errorlevel% neq 0 (
    echo ======================================================================
    echo [X] PERINGATAN: File ini WAJIB dijalankan sebagai Administrator!
    echo ======================================================================
    echo Caranya:
    echo 1. Tutup jendela ini.
    echo 2. KLIK KANAN pada file BUKA_AKSES_JARINGAN_FIREWALL.bat
    echo 3. Pilih "Run as administrator"
    echo ======================================================================
    echo.
    pause
    exit /b
)

echo [*] Menambahkan izin Port 5173, 5174, dan 8000 ke Windows Firewall...
netsh advfirewall firewall delete rule name="Kalebox Web App" >nul 2>&1
netsh advfirewall firewall add rule name="Kalebox Web App" dir=in action=allow protocol=TCP localport=5173,5174,8000 profile=any

echo [*] Memastikan jaringan diatur sebagai Private...
powershell -Command "Get-NetConnectionProfile | Set-NetConnectionProfile -NetworkCategory Private" >nul 2>&1

echo.
echo ======================================================================
echo            [V] IZIN FIREWALL BERHASIL DIBUKA DENGAN SUKSES!
echo ======================================================================
echo Sekarang PC Server sudah mengizinkan perangkat lain untuk masuk.
echo.
echo Silakan coba refresh Chrome di PC Windows 8.1 sekarang:
echo http://192.168.1.50:5173
echo ======================================================================
echo.
pause
