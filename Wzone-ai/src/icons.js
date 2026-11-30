import { join, dirname } from "node:path";
import { fileURLToPath } from "node:url";

/*
| The connector shows as CpsDesk, with the CpsDesk mark. Clients find an icon
| one of two ways - the `icons` the server sends back from initialize, or a
| favicon on this origin - so both serve the same files, from public/:
|
|   cpsdesk-icon-32.png    favicon.ico
|   cpsdesk-icon-192.png   icon.png, apple-touch-icon.png
|   cpsdesk-icon-512.png   the large one, for serverInfo
|
| The `icons` need this server's own address (MCP_PUBLIC_URL). Without it -
| a public-mode server - they fall back to the logo uploaded in the portal's
| Settings, as before.
*/

export const BRAND_NAME = "CpsDesk";

const PUBLIC_DIR = join(dirname(fileURLToPath(import.meta.url)), "..", "public");
const ICON_SIZES = [512, 192, 32];

function iconFile(size) {
  return `cpsdesk-icon-${size}.png`;
}

export function mountIcons(app) {
  // An hour's cache, not forever: a new mark shows up within the day.
  const send = (file) => (req, res) => {
    res.set("Cache-Control", "public, max-age=3600");
    res.type("png").sendFile(join(PUBLIC_DIR, file));
  };
  for (const size of ICON_SIZES) {
    app.get(`/${iconFile(size)}`, send(iconFile(size)));
  }
  app.get("/favicon.ico", send(iconFile(32)));
  app.get(["/icon.png", "/apple-touch-icon.png"], send(iconFile(192)));
}

/** The `icons` entry for an McpServer's serverInfo. */
export function serverIcons() {
  const base = (process.env.MCP_PUBLIC_URL || "").replace(/\/+$/, "");
  if (!base) {
    const portal = (process.env.WZONE_BASE_URL || "").replace(/\/+$/, "");
    return { icons: [{ src: `${portal}/logo.png` }] };
  }
  return {
    icons: ICON_SIZES.map((size) => ({
      src: `${base}/${iconFile(size)}`,
      mimeType: "image/png",
      sizes: [`${size}x${size}`],
    })),
  };
}
