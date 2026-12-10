-- Paso 4 · purgas por retención: las tareas diarias corrieron (queda constancia en la bitácora). Solo lectura.
\pset format unaligned
\pset footer off
\pset tuples_only on
select case when max(created_at) > now() - interval '26 hours' then 'OK   ' else 'FALLA' end
       || ' P4 La purga diaria (escudo:retention) corrió en las últimas 26 horas  [' || coalesce(to_char(max(created_at) at time zone 'America/Lima', 'DD/MM HH24:MI'), 'nunca') || ']'
  from audit_logs where action = 'retention_purged';
