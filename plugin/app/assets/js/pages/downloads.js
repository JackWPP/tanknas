// Download center full page (#/downloads). Thin wrapper around downloads-ui.mountPage.
import { mountPage } from '../downloads-ui.js';

export async function mount(view, ctx) {
  return mountPage(view, ctx);
}

export default { mount };
