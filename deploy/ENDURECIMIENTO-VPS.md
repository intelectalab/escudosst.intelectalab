# Endurecimiento del servidor (VPS) · docs/15 §2.1

Guía y procedimiento operativo para asegurar el servidor Linux de producción de **EscudoSST** (Contabo u otro VPS Ubuntu LTS) sin afectar otros servicios compartidos (como ActivaCRM en `activa`).

Para comprobar el estado actual sin modificar nada, ejecuta en el servidor:

```bash
./deploy/escudo.sh hardening-check
# o directamente:
bash deploy/harden-vps.sh --check
```

---

## 1. Sistema base y actualizaciones automáticas de seguridad

- Usar **Ubuntu LTS** mínimo, sin servicios innecesarios.
- Activar parches automáticos de seguridad con `unattended-upgrades`:
  ```bash
  sudo apt-get update && sudo apt-get install -y unattended-upgrades apt-listchanges
  sudo dpkg-reconfigure -f noninteractive unattended-upgrades
  ```
- Configurar `/etc/apt/apt.conf.d/50unattended-upgrades` para instalar parches de `${distro_id}:${distro_codename}-security` a diario y **sin reinicio automático en horario laboral** (`Unattended-Upgrade::Automatic-Reboot "false";` — planificar reinicios en ventana acordada tras confirmar que el desbloqueo LUKS está listo).

---

## 2. Firewall (`ufw`)

Regla general (`docs/15 §2.1`): **todo cerrado por defecto**, solo entran `80/tcp`, `443/tcp`, `443/udp` (HTTP/3) y SSH (`22/tcp`). Ningún contenedor de base de datos ni Redis expone puertos públicos (`compose.prod.yml`).

```bash
sudo ufw default deny incoming
sudo ufw default allow outgoing
sudo ufw allow 80/tcp comment 'HTTP'
sudo ufw allow 443/tcp comment 'HTTPS'
sudo ufw allow 443/udp comment 'HTTP3'
# Si tienes IP fija de administración o VPN (recomendado):
sudo ufw allow from <IP_ADMIN>/32 to any port 22 proto tcp comment 'SSH admin'
# (Si aún no hay IP fija, mantener 22/tcp + fail2ban + llave obligatoria)
sudo ufw enable
sudo ufw status verbose
```

> **Cuidado en servidor compartido:** nunca ejecutar `ufw reset` sin volver a abrir `22`, `80` y `443` antes de habilitar, ni abrir puertos de PostgreSQL (`5432`) o Redis (`6379`).

---

## 3. Protección contra intentos repetidos (`fail2ban`)

Instalar y activar la cárcel de SSH con bloqueo progresivo (`deploy/harden-vps.sh --apply` crea `/etc/fail2ban/jail.d/escudosst.local`):

```ini
[sshd]
enabled = true
port = ssh
backend = systemd
maxretry = 5
findtime = 10m
bantime = 1h
bantime.increment = true
bantime.factor = 2
bantime.maxtime = 1w
```

Comprobar estado: `sudo fail2ban-client status sshd`.

---

## 4. SSH solo con llave, sin contraseña y con segundo factor (MFA)

### 4.1 Configuración base de `sshd`

Crear `/etc/ssh/sshd_config.d/99-escudosst.conf` (lo hace `deploy/harden-vps.sh --apply` solo después de verificar que existe al menos una llave en `authorized_keys`):

```sshdconfig
PasswordAuthentication no
KbdInteractiveAuthentication no
PubkeyAuthentication yes
PermitEmptyPasswords no
PermitRootLogin prohibit-password
MaxAuthTries 3
X11Forwarding no
AllowAgentForwarding no
AllowTcpForwarding no
ClientAliveInterval 300
ClientAliveCountMax 2
```

Validar siempre **antes** de recargar:

```bash
sudo sshd -t && sudo systemctl reload ssh
```

### 4.2 Usuario administrador no-root (recomendado al migrar a VPS dedicado)

1. Crear usuario: `sudo adduser escudo-ops && sudo usermod -aG sudo,docker escudo-ops`.
2. Copiar llave pública en `/home/escudo-ops/.ssh/authorized_keys` (`chmod 700 ~/.ssh && chmod 600 ~/.ssh/authorized_keys`).
3. **Probar en otra terminal** que `ssh escudo-ops@<servidor>` entra y `sudo -v` funciona.
4. Recién entonces cambiar `PermitRootLogin no` en `/etc/ssh/sshd_config.d/99-escudosst.conf`, correr `sudo sshd -t && sudo systemctl reload ssh`.

### 4.3 Segundo factor (MFA) en SSH

Para exigir **llave SSH + código TOTP (Google/Microsoft Authenticator)** al entrar por SSH:

1. Instalar módulo PAM:
   ```bash
   sudo apt-get install -y libpam-google-authenticator
   ```
2. Con el usuario administrador (sin `sudo`), generar el secreto y **guardar los códigos de emergencia fuera del servidor**:
   ```bash
   google-authenticator -t -d -f -r 3 -R 30 -w 3
   ```
3. Agregar al inicio de `/etc/pam.d/sshd`:
   ```
   auth required pam_google_authenticator.so nullok
   ```
   *(quitar `nullok` una vez que todos los administradores hayan configurado su TOTP).*
4. En `/etc/ssh/sshd_config.d/99-escudosst.conf`:
   ```sshdconfig
   KbdInteractiveAuthentication yes
   AuthenticationMethods publickey,keyboard-interactive
   ```
5. Mantener abierta una sesión SSH activa, validar con `sudo sshd -t && sudo systemctl reload ssh` y probar el ingreso en una **segunda ventana** antes de cerrar la primera.

---

## 5. Cifrado de volumen de datos con LUKS y desbloqueo remoto

En un VPS dedicado nuevo (o con un disco/volumen adicional montado para `/var/lib/docker/volumes` y `/var/www/escudosst`):

### 5.1 Crear el volumen cifrado LUKS2

```bash
sudo apt-get install -y cryptsetup
# ATENCIÓN: reemplaza /dev/sdb por el disco/volumen vacío de datos (BORRA su contenido)
sudo cryptsetup luksFormat --type luks2 --cipher aes-xts-plain64 --key-size 512 --hash sha512 /dev/sdb
sudo cryptsetup open /dev/sdb escudo_data
sudo mkfs.ext4 /dev/mapper/escudo_data
sudo mkdir -p /mnt/escudo-data
sudo mount /dev/mapper/escudo_data /mnt/escudo-data
```

**Resguardo obligatorio de la cabecera LUKS (fuera del servidor):**

```bash
sudo cryptsetup luksHeaderBackup /dev/sdb --header-backup-file /tmp/luks-header-escudo.img
# Copiar /tmp/luks-header-escudo.img a un lugar seguro fuera del VPS y borrarlo de /tmp
```

### 5.2 Desbloqueo remoto al arranque (sin guardar la llave en el VPS)

Opción A — **SSH de arranque (`dropbear-initramfs`)** (más simple y controlable):

1. Instalar `sudo apt-get install -y dropbear-initramfs`.
2. Copiar las llaves públicas autorizadas a `/etc/dropbear/initramfs/authorized_keys` (permisos `600`).
3. En `/etc/dropbear/initramfs/dropbear.conf`: `DROPBEAR_OPTIONS="-I 180 -j -k -p 2222 -s"`.
4. Registrar el volumen en `/etc/crypttab` (`escudo_data UUID=<uuid-particion> none luks,discard`) y regenerar initramfs: `sudo update-initramfs -u`.
5. Al reiniciar el VPS, el arranque espera en puerto `2222` hasta que un administrador entre con `ssh -p 2222 root@<ip>` y ejecute `cryptroot-unlock` ingresando la clave desde su gestor de contraseñas.

Opción B — **NBDE automático (Clevis + Tang en un servidor externo)**: permite desbloqueo automático al arrancar mientras el servidor Tang externo sea accesible, sin guardar la frase en el disco del VPS.

### 5.3 Procedimiento de desbloqueo manual (contingencia)

Si falla la red o `dropbear-initramfs` tras un reinicio:
1. Abrir la **consola VNC / KVM** desde el panel de Contabo.
2. Escribir la frase de desbloqueo LUKS (guardada en el gestor de contraseñas del responsable).
3. Verificar que el volumen montó (`lsblk` y `df -h /mnt/escudo-data`) y confirmar que los servicios arrancaron (`./deploy/escudo.sh smoke`).

---

## 6. Red del kernel (`sysctl`) y Docker sin root

- `deploy/harden-vps.sh --apply` crea `/etc/sysctl.d/99-escudosst.conf` con protección SYN cookies (`net.ipv4.tcp_syncookies = 1`), filtro de ruta inversa (`rp_filter = 1`) y rechazo de redirecciones ICMP.
- Los contenedores de EscudoSST corren sin `root`, con `no-new-privileges`, `cap_drop: ALL` en PHP y sistema de archivos de solo lectura en `proxy`; esto se verifica en cada despliegue con el paso **P3** de la revisión acumulada.

---

## 7. Cómo aplicar el script automatizado

```bash
# 1. Solo revisar (no cambia nada):
bash deploy/harden-vps.sh --check

# 2. Aplicar endurecimiento base (UFW, fail2ban, SSH solo llave, unattended-upgrades, sysctl):
sudo bash deploy/harden-vps.sh --apply

# Opcional: limitar SSH a una IP fija o rango VPN
sudo ADMIN_SSH_CIDR=203.0.113.10/32 bash deploy/harden-vps.sh --apply
```
