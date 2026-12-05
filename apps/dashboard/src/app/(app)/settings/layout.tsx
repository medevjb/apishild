import { SettingsNav } from "@/components/settings/settings-nav";

// The console is gated on the client by GET /me (AppShell renders children only once the
// session is known), so this segment is intentionally not rendered during prerendering.
export const instant = false;

export default function SettingsLayout({ children }: LayoutProps<"/settings">) {
  return (
    <div className="mx-auto flex w-full max-w-6xl flex-col gap-6 lg:flex-row">
      <SettingsNav />
      <div className="min-w-0 flex-1 space-y-6">{children}</div>
    </div>
  );
}
