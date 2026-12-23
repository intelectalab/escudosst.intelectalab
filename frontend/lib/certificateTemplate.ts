/** Texto base de una plantilla de certificado: viene escrito para que solo haya que ajustarlo. Los {{datos}} se llenan solos. */
export const CERTIFICATE_TEMPLATE_HTML =
  "<p>Se certifica que</p>" +
  "<h2>{{nombre}}</h2>" +
  "<p>con documento {{documento}}, participó en la capacitación</p>" +
  "<h3>«{{curso}}»</h3>" +
  "<p>con una duración de {{horas}} horas, el {{fecha_emision}}.</p>";
