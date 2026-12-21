#!/usr/bin/env bash
# Endurecimiento y comprobación del VPS de EscudoSST (docs/15 §2.1).
#   bash deploy/harden-vps.sh --check     Solo lectura: comprueba UFW, fail2ban, actualizaciones, SSH, sysctl y LUKS.
#   sudo bash deploy/harden-vps.sh --apply  Aplica endurecimiento base sin tocar nginx ni otros servicios compartidos.
#     Variables opcionales en --apply:
#       ADMIN_SSH_CIDR="203.0.113.10/32"  Limita el puerto 22 a esa IP/rango (si está vacío, mantiene 22 abierto con fail2ban).
#       DISABLE_ROOT_SSH=1                Fija PermitRootLogin no (solo si ya existe usuario no-root con llave y sudo).
set -euo pipefail

MODE="${1:---check}"
ok=0; warn=0; fail=0

say_ok()   { echo "  OK     $1"; ok=$((ok + 1)); }
say_warn() { echo "  AVISO  $1"; warn=$((warn + 1)); }
say_fail() { echo "  FALLA  $1"; fail=$((fail + 1)); }

check_vps() {
  echo "== Comprobación de endurecimiento del servidor (docs/15 §2.1) =="

  # 1. Firewall UFW
  if command -v ufw >/dev/null 2>&1; then
    local st
    st="$(ufw status verbose 2>/dev/null || true)"
    if echo "$st" | grep -qi '^Status: active'; then
      say_ok "Firewall UFW activo"
      if echo "$st" | grep -qi 'Default: deny (incoming)'; then
        say_ok "Firewall UFW bloquea entradas por defecto (deny incoming)"
      else
        say_fail "Firewall UFW no tiene 'deny (incoming)' por defecto"
      fi
    else
      say_fail "Firewall UFW inactivo"
    fi
  else
    say_fail "UFW no está instalado"
  fi

  # 2. Fail2ban
  if systemctl is-active --quiet fail2ban 2>/dev/null; then
    say_ok "fail2ban activo"
  else
    say_fail "fail2ban no está activo"
  fi

  # 3. Actualizaciones automáticas de seguridad
  if systemctl is-active --quiet unattended-upgrades 2>/dev/null || [ -f /etc/apt/apt.conf.d/20auto-upgrades ]; then
    say_ok "Actualizaciones automáticas de seguridad habilitadas (unattended-upgrades)"
  else
    say_fail "unattended-upgrades no está activo"
  fi

  # 4. SSH (sshd -T)
  if command -v sshd >/dev/null 2>&1; then
    local cfg
    cfg="$(sshd -T 2>/dev/null || true)"
    if echo "$cfg" | grep -qi '^passwordauthentication no$'; then
      say_ok "SSH: acceso por contraseña desactivado (solo llave)"
    else
      say_fail "SSH: PasswordAuthentication no está en 'no'"
    fi
    if echo "$cfg" | grep -qi '^pubkeyauthentication yes$'; then
      say_ok "SSH: autenticación por llave pública activa"
    else
      say_fail "SSH: PubkeyAuthentication no está en 'yes'"
    fi
    if echo "$cfg" | grep -qi '^permitemptypasswords no$'; then
      say_ok "SSH: contraseñas vacías prohibidas"
    else
      say_fail "SSH: PermitEmptyPasswords no está en 'no'"
    fi
    if echo "$cfg" | grep -qiE '^permitrootlogin (no|without-password|prohibit-password)$'; then
      local prl
      prl="$(echo "$cfg" | awk '/^permitrootlogin /{print $2; exit}')"
      say_ok "SSH: root sin contraseña (PermitRootLogin $prl)"
    else
      say_fail "SSH: PermitRootLogin permite contraseña"
    fi
  else
    say_warn "No se encontró sshd en PATH para inspeccionar"
  fi

  # 5. Kernel / red (SYN cookies)
  if [ "$(sysctl -n net.ipv4.tcp_syncookies 2>/dev/null || echo 0)" = "1" ]; then
    say_ok "Kernel: protección SYN cookies activa"
  else
    say_warn "Kernel: net.ipv4.tcp_syncookies no está en 1"
  fi

  # 6. Cifrado de disco LUKS (informativo en VPS compartido ya aprovisionado)
  if command -v lsblk >/dev/null 2>&1 && lsblk -no TYPE,FSTYPE 2>/dev/null | grep -qiE 'crypt|crypto_LUKS'; then
    say_ok "Cifrado de volumen LUKS activo"
  else
    say_warn "Sin volumen LUKS detectado (ver deploy/ENDURECIMIENTO-VPS.md §5 al aprovisionar disco de datos)"
  fi

  echo "Resumen endurecimiento: ${ok} bien, ${warn} avisos, ${fail} con falla"
  [ "$fail" -eq 0 ]
}

apply_vps() {
  [ "$(id -u)" -eq 0 ] || { echo "Ejecuta --apply con sudo/root." >&2; exit 1; }

  # Salvaguarda crítica: no desactivar contraseña SSH si no hay ninguna llave autorizada.
  local has_key=0
  for f in /root/.ssh/authorized_keys /home/*/.ssh/authorized_keys; do
    if [ -s "$f" ] && grep -qE '^ssh-|^ecdsa-|^sk-' "$f" 2>/dev/null; then
      has_key=1
      break
    fi
  done
  if [ "$has_key" -eq 0 ]; then
    echo "DETENIDO: no se encontró ninguna llave pública en authorized_keys. Agrega tu llave SSH antes de ejecutar --apply." >&2
    exit 1
  fi

  echo ">> 1/5 Instalando paquetes base (ufw, fail2ban, unattended-upgrades)"
  DEBIAN_FRONTEND=noninteractive apt-get update -qq
  DEBIAN_FRONTEND=noninteractive apt-get install -y -qq ufw fail2ban unattended-upgrades

  echo ">> 2/5 Configurando actualizaciones automáticas de seguridad"
  cat > /etc/apt/apt.conf.d/20auto-upgrades <<'EOF'
APT::Periodic::Update-Package-Lists "1";
APT::Periodic::Unattended-Upgrade "1";
APT::Periodic::AutocleanInterval "7";
EOF
  systemctl enable --now unattended-upgrades

  echo ">> 3/5 Configurando firewall UFW (80, 443 y SSH)"
  ufw default deny incoming
  ufw default allow outgoing
  ufw allow 80/tcp comment 'HTTP'
  ufw allow 443/tcp comment 'HTTPS'
  ufw allow 443/udp comment 'HTTP3'
  if [ -n "${ADMIN_SSH_CIDR:-}" ]; then
    ufw allow from "$ADMIN_SSH_CIDR" to any port 22 proto tcp comment 'SSH admin'
  else
    ufw allow 22/tcp comment 'SSH'
  fi
  ufw --force enable

  echo ">> 4/5 Configurando fail2ban y sysctl"
  mkdir -p /etc/fail2ban/jail.d
  cat > /etc/fail2ban/jail.d/escudosst.local <<'EOF'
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
EOF
  systemctl enable --now fail2ban
  systemctl restart fail2ban

  cat > /etc/sysctl.d/99-escudosst.conf <<'EOF'
net.ipv4.tcp_syncookies = 1
net.ipv4.conf.all.rp_filter = 1
net.ipv4.conf.default.rp_filter = 1
net.ipv4.conf.all.accept_redirects = 0
net.ipv4.conf.default.accept_redirects = 0
net.ipv4.conf.all.send_redirects = 0
net.ipv4.conf.all.accept_source_route = 0
EOF
  sysctl --system >/dev/null

  echo ">> 5/5 Configurando SSH solo con llave"
  local root_policy="prohibit-password"
  [ "${DISABLE_ROOT_SSH:-0}" = "1" ] && root_policy="no"
  mkdir -p /etc/ssh/sshd_config.d
  cat > /etc/ssh/sshd_config.d/99-escudosst.conf <<EOF
PasswordAuthentication no
KbdInteractiveAuthentication no
PubkeyAuthentication yes
PermitEmptyPasswords no
PermitRootLogin ${root_policy}
MaxAuthTries 3
X11Forwarding no
AllowAgentForwarding no
ClientAliveInterval 300
ClientAliveCountMax 2
EOF
  sshd -t
  systemctl reload ssh 2>/dev/null || systemctl reload sshd

  echo ">> Endurecimiento aplicado. Verificando resultado:"
  check_vps
}

case "$MODE" in
  --check|check) check_vps ;;
  --apply|apply) apply_vps ;;
  *)
    echo "Uso: bash deploy/harden-vps.sh [--check | --apply]" >&2
    exit 1
    ;;
esac
