\pset footer off
\pset tuples_only on
-- P33 (M-DSH §8, RN-DSH-06): el mes en curso queda provisional y los meses terminados, cerrados.
select case when count(*) filter (where status = 'closed' and period_start >= date_trunc('month', now() at time zone 'America/Lima')::date) = 0
             and count(*) filter (where status = 'provisional' and period_end < date_trunc('month', now() at time zone 'America/Lima')::date
                                    and period_end = (date_trunc('month', period_start) + interval '1 month - 1 day')::date) = 0
            then 'OK   ' else 'FALLA' end
       || ' P33 El mes en curso no está cerrado y los meses terminados sí  [' || count(*) filter (where status = 'closed') || ' cerrados, '
       || count(*) filter (where status = 'provisional') || ' provisionales]'
  from kpi_snapshots where deleted_at is null;
