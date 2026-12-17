import { useContext, useEffect, useRef } from "react";
import { useLocation } from "react-router-dom";
import { IntegrationContext } from "../../context/integration/IntegrationContext";
import { useWpApiSettings } from "../../hooks/useWpApiSettings";
import { API_URL } from "../../config/SyncNameConfig";

// Vista que muestra cada ruta de App.tsx (sin integración siempre se ve el alta)
const VIEWS: Record<string, string> = {
  "/": "dashboard",
  "/order": "orders",
  "/invoice": "invoices",
  "/configuration": "configuration",
  "/jobs": "jobs",
  "/error": "error",
};

function viewOf(pathname: string, hasIntegration: boolean): string {
  if (!hasIntegration) {
    return "onboarding";
  }
  return VIEWS[pathname] ?? "not_found";
}

/**
 * Registra cada acceso a una vista (POST …/views)
 * No bloquea ni avisa al usuario: si el registro falla, se ignora.
 */
export function ViewTracker() {
  // "/configuration/" también abre Configuración: sin la barra final, como espera POST …/views
  const pathname = useLocation().pathname.replace(/\/+$/, "") || "/";
  const { hasIntegrations } = useContext(IntegrationContext) ?? { hasIntegrations: () => false };
  const { nonce, rootUrl } = useWpApiSettings();
  const lastTracked = useRef<string | null>(null);
  const view = viewOf(pathname, hasIntegrations());

  useEffect(() => {
    const key = `${view} ${pathname}`;
    if (!rootUrl || lastTracked.current === key) {
      return;
    }
    lastTracked.current = key;
    fetch(`${rootUrl}${API_URL}/views`, {
      method: "POST",
      keepalive: true,
      headers: { "Content-Type": "application/json", "X-WP-Nonce": nonce },
      body: JSON.stringify({ view, path: pathname }),
    }).catch(() => undefined);
  }, [view, pathname, nonce, rootUrl]);

  return null;
}
