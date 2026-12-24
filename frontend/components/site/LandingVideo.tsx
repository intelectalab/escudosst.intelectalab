"use client";

// Video de la portada: el que eligió el dueño en Sitio web › Video de la portada (archivo, YouTube o Vimeo) y, si no
// eligió ninguno, el recorrido de fábrica. No arranca solo: la persona decide verlo.

import { useState } from "react";
import { VideoBlock } from "@/components/site/VideoBlock";
import { assetUrl, type HomeVideo } from "@/lib/site";

const TITLE = "Recorrido por EscudoSST";

export function LandingVideo({ video }: { video: HomeVideo | null }) {
  const [playing, setPlaying] = useState(false);
  const external = video && video.provider !== "upload" && video.url ? video.url : null;
  const src = (video?.provider === "upload" ? assetUrl(video.file_id) : null) ?? "/sitio/recorrido.mp4";

  if (playing && external) return <VideoBlock url={external} title={TITLE} />;

  return (
    <div className="relative aspect-video overflow-hidden rounded-md bg-[var(--site-navy-title)]">
      {playing ? (
        <video src={src} controls autoPlay playsInline onEnded={() => setPlaying(false)} aria-label={TITLE} className="h-full w-full" />
      ) : (
        <>
          {/* eslint-disable-next-line @next/next/no-img-element */}
          <img src="/sitio/portada.jpg" alt="Un equipo con cascos y chalecos conversa en una obra" loading="lazy" className="h-full w-full object-cover" />
          <button
            type="button"
            onClick={() => setPlaying(true)}
            data-track="portada-video"
            className="absolute left-4 top-4 inline-flex min-h-[52px] items-center gap-3 rounded bg-[var(--site-amber)] px-5 font-bold text-[var(--site-navy-title)] hover:brightness-95 focus-visible:outline focus-visible:outline-4 focus-visible:outline-offset-2 focus-visible:outline-white sm:left-8 sm:top-8"
          >
            <svg width="16" height="18" viewBox="0 0 18 20" aria-hidden="true"><path d="M0 0v20l18-10z" fill="currentColor" /></svg>
            Ver el recorrido
          </button>
        </>
      )}
    </div>
  );
}
