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
