# docs/12 §3: «make verify» corre lo mismo que la revisión de GitHub (tools/verificar/verificar.sh).
.PHONY: verify verify-esquema verify-esquema-pg16 verify-backend verify-frontend

verify:
	bash tools/verificar/verificar.sh todo

verify-esquema:
	bash tools/verificar/verificar.sh esquema

verify-esquema-pg16:
	PG=16 bash tools/verificar/verificar.sh esquema

verify-backend:
	bash tools/verificar/verificar.sh backend

verify-frontend:
	bash tools/verificar/verificar.sh frontend

# docs/12 §7: carga en endpoints públicos con k6 en Docker (tools/carga). BASE=… para otro entorno.
.PHONY: carga
carga:
	bash tools/carga/correr.sh

# docs/12 §1, §5 y §8: pruebas de punta a punta (Playwright) y de accesibilidad (axe) en un entorno desechable
# (compose.e2e.yml + datos de demostración). make e2e-mantener deja el entorno arriba al terminar.
.PHONY: e2e e2e-mantener
e2e:
	bash tools/e2e/correr.sh

e2e-mantener:
	E2E_KEEP=1 bash tools/e2e/correr.sh
