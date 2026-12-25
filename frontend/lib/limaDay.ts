// «Hoy» en hora de Lima, como lo cuenta el servidor. Con toISOString() la fecha sale en hora universal y desde las
// 7 p. m. ya es la de mañana: el servidor la rechaza por futura.

const LIMA = new Intl.DateTimeFormat("en-CA", { timeZone: "America/Lima", year: "numeric", month: "2-digit", day: "2-digit" });

/** Fecha de Lima en AAAA-MM-DD; «offset» suma o resta días. */
export const limaDay = (offset = 0): string => LIMA.format(new Date(Date.now() + offset * 86_400_000));

/** Mes de Lima en AAAA-MM. */
export const limaMonth = (): string => limaDay().slice(0, 7);
