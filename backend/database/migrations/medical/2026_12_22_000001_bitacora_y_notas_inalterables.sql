-- ---------- Bitácora médica fiable y notas clínicas inalterables (revisión de seguridad 22/12/2026) ----------
-- La bitácora de accesos solo acepta filas del usuario y la re-autenticación de la sesión (las que escribe med_log_access):
-- desde la aplicación no se puede anotar un acceso a nombre de otra persona ni con otra re-autenticación.
DROP POLICY IF EXISTS rls_medical_access_logs_company_insert ON medical_access_logs;
CREATE POLICY rls_medical_access_logs_company_insert ON medical_access_logs FOR INSERT TO escudo_med_app
  WITH CHECK (company_id = NULLIF(current_setting('app.company_id', true), '')::uuid
              AND user_id = app_user_id()
              AND reauth_session_id = app_reauth_session_id());

-- Las correcciones de una nota clínica crean una nota nueva (amended_note_id): su contenido, su autor y su trabajador no se
-- reescriben ni la nota se da de baja, para ningún rol.
CREATE OR REPLACE FUNCTION public.trg_clinical_notes_immutable() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
  IF (NEW.company_id, NEW.surveillance_case_id, NEW.worker_id, NEW.note_type, NEW.noted_at, NEW.author_user_id, NEW.subjective,
      NEW.objective, NEW.assessment, NEW.plan, NEW.diagnoses, NEW.is_confidential, NEW.amended_note_id, NEW.created_at, NEW.created_by, NEW.deleted_at)
     IS DISTINCT FROM
     (OLD.company_id, OLD.surveillance_case_id, OLD.worker_id, OLD.note_type, OLD.noted_at, OLD.author_user_id, OLD.subjective,
      OLD.objective, OLD.assessment, OLD.plan, OLD.diagnoses, OLD.is_confidential, OLD.amended_note_id, OLD.created_at, OLD.created_by, OLD.deleted_at) THEN
    RAISE EXCEPTION 'La nota clínica es inalterable: registre una nota nueva que la corrija (amended_note_id)'
      USING ERRCODE = 'insufficient_privilege';
  END IF;
  RETURN NEW;
END $$;
DROP TRIGGER IF EXISTS trg_clinical_notes_immutable ON clinical_notes;
CREATE TRIGGER trg_clinical_notes_immutable BEFORE UPDATE ON clinical_notes FOR EACH ROW EXECUTE FUNCTION trg_clinical_notes_immutable();

