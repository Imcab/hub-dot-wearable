# Hub and dot 2026
# Prepara la laptop servidor para que las placas lleguen a Apache (PHP + MySQL) y a Mosquitto,
# y para que el dashboard se conecte a Mosquitto por WebSocket.
# Correr UNA vez como administrador:
#   clic derecho en PowerShell -> Ejecutar como administrador, y luego
#   powershell -ExecutionPolicy Bypass -File "C:\Users\zorri\Downloads\hub-dot-wearable\database\configurar_laptop.ps1"

$ErrorActionPreference = 'Stop'

$admin = ([Security.Principal.WindowsPrincipal][Security.Principal.WindowsIdentity]::GetCurrent()).IsInRole(
    [Security.Principal.WindowsBuiltInRole]::Administrator)
if (-not $admin) { throw 'Abre PowerShell como administrador y vuelve a correr el script.' }

# 1) Mosquitto 2.x solo escucha en localhost si no se configura un listener: abrirlo a la red
$conf = 'C:\Program Files\mosquitto\mosquitto.conf'
$marca = '# --- hub-dot ---'
if (-not (Select-String -Path $conf -SimpleMatch $marca -Quiet)) {
    Add-Content -Path $conf -Encoding ascii -Value @"

$marca
# Escucha en todas las interfaces para que las placas se conecten por WiFi.
# Sin usuario: cualquiera en la misma red puede publicar/leer. Suficiente para el laboratorio.
listener 1883 0.0.0.0
allow_anonymous true
"@
    Write-Host 'mosquitto.conf: listener 1883 agregado'
} else {
    Write-Host 'mosquitto.conf: ya estaba configurado'
}
# El dashboard (navegador) habla MQTT sobre WebSocket: segundo listener en el 9001
$marcaWs = '# --- hub-dot dashboard ---'
if (-not (Select-String -Path $conf -SimpleMatch $marcaWs -Quiet)) {
    Add-Content -Path $conf -Encoding ascii -Value @"

$marcaWs
# MQTT sobre WebSocket para el dashboard (MQTT.js en el navegador)
listener 9001 0.0.0.0
protocol websockets
"@
    Write-Host 'mosquitto.conf: listener WebSocket 9001 agregado'
}
Restart-Service mosquitto
Write-Host 'Servicio mosquitto reiniciado'

# 2) Firewall: dejar entrar HTTP (Apache de XAMPP) y MQTT en redes privadas y de dominio
$reglas = @(
    @{ Nombre = 'hub-dot Apache (HTTP 80)';   Puerto = 80 },
    @{ Nombre = 'hub-dot Mosquitto (MQTT 1883)'; Puerto = 1883 },
    @{ Nombre = 'hub-dot Mosquitto WebSocket (9001)'; Puerto = 9001 }
)
foreach ($r in $reglas) {
    if (-not (Get-NetFirewallRule -DisplayName $r.Nombre -ErrorAction SilentlyContinue)) {
        New-NetFirewallRule -DisplayName $r.Nombre -Direction Inbound -Protocol TCP -LocalPort $r.Puerto `
            -Action Allow -Profile Private,Domain | Out-Null
        Write-Host "Firewall: abierta la regla '$($r.Nombre)'"
    } else {
        Write-Host "Firewall: la regla '$($r.Nombre)' ya existia"
    }
}

# 3) Las reglas solo aplican si el WiFi esta marcado como red PRIVADA
Write-Host ''
Get-NetConnectionProfile | ForEach-Object {
    Write-Host "Red '$($_.Name)' ($($_.InterfaceAlias)): $($_.NetworkCategory)"
    if ($_.NetworkCategory -eq 'Public') {
        Write-Host "  OJO: es Publica. Si es tu red de confianza (casa/laboratorio) cambiala a Privada:"
        Write-Host "  Configuracion -> Red e Internet -> Wi-Fi -> $($_.Name) -> Tipo de perfil de red -> Privada"
    }
}
Write-Host ''
Write-Host 'Listo. IP de esta laptop:'
Get-NetIPAddress -AddressFamily IPv4 | Where-Object { $_.IPAddress -notlike '127.*' -and $_.IPAddress -notlike '169.254.*' } |
    ForEach-Object { Write-Host "  $($_.IPAddress)  ($($_.InterfaceAlias))" }
