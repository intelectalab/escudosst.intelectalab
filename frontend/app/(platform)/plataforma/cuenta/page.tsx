"use client";

import { AccountPanel } from "@/components/AccountPanel";
import { roleLabel, usePlatformUser } from "@/components/PlatformContext";

export default function PlataformaCuentaPage() {
  const user = usePlatformUser();
  return <AccountPanel user={user} roleLabel="Rol" roleValue={roleLabel(user)} />;
}
