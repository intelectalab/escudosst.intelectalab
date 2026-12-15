-- RN-CAP-07: verificación pública por la huella del código. Dueño escudo_definer: si la migración no pudo
-- reemplazarla, aplicar como superusuario:  psql -U <superusuario> -d escudo_main -f este_archivo
CREATE OR REPLACE FUNCTION public.public_verify_certificate(p_code text, p_channel text DEFAULT 'public_web',
                                                            p_ip_hash bytea DEFAULT NULL, p_user_agent text DEFAULT NULL)
RETURNS jsonb
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
DECLARE
  c training_certificates;
  v_code text := upper(regexp_replace(coalesce(p_code, ''), '[^A-Za-z0-9]', '', 'g'));
  v_result text;
  v_company text;
  out jsonb;
BEGIN
  IF length(v_code) < 12 OR length(v_code) > 32 THEN
    RETURN jsonb_build_object('result', 'invalid');
  END IF;
  -- RN-CAP-07: el código no se guarda; se busca por su huella (o por la del código impreso antes del cambio).
  SELECT * INTO c FROM training_certificates
   WHERE (verification_hash = sha256(convert_to(v_code, 'UTF8')) OR legacy_verification_hash = sha256(convert_to(v_code, 'UTF8')))
     AND deleted_at IS NULL LIMIT 1;
  IF c.id IS NULL THEN
    RETURN jsonb_build_object('result', 'invalid');
  END IF;
  v_result := CASE
    WHEN NOT c.public_verification_enabled THEN 'not_public'
    WHEN c.status = 'voided' THEN 'voided'
    WHEN c.status = 'pending_validation' THEN 'pending_validation'
    WHEN c.status = 'expired' OR (c.expires_on IS NOT NULL AND c.expires_on < (now() AT TIME ZONE 'America/Lima')::date) THEN 'expired'
    ELSE 'valid' END;
  SELECT coalesce(trade_name, legal_name) INTO v_company FROM companies WHERE id = c.company_id;
  IF v_result = 'not_public' THEN
    out := jsonb_build_object('result', 'not_public', 'company', v_company);
  ELSE
    out := jsonb_build_object('result', v_result, 'certificate_code', c.certificate_code, 'holder_name', c.holder_name,
                              'holder_document_masked', c.holder_document_masked, 'course_title', c.course_title,
                              'hours', c.hours, 'issued_on', c.issued_on, 'expires_on', c.expires_on, 'company', v_company);
  END IF;
  INSERT INTO certificate_verifications (company_id, certificate_id, queried_code, channel, result, response_snapshot, ip_hash, user_agent)
  VALUES (c.company_id, c.id, left(v_code, 4) || '…', p_channel, v_result, out, p_ip_hash, left(p_user_agent, 300));
  RETURN out;
END $$;
ALTER FUNCTION public.public_verify_certificate(text, text, bytea, text) OWNER TO escudo_definer;
