import './bootstrap';

import { createRoot } from 'react-dom/client';

import TemplateDetail, { type TemplatePage } from '@/components/templates/TemplateDetail';
import TemplateLibrary from '@/components/templates/TemplateLibrary';
import { readJsonAttribute } from '@/lib/requestJson';
import type { TemplatePageBase } from '@/templates/model';

const mount = document.getElementById('templates-page');

if (mount) {
  const page = readJsonAttribute<TemplatePageBase & { template?: TemplatePage['template'] }>(mount, 'data-page');

  if (page !== null && typeof page === 'object' && page.urls) {
    const root = createRoot(mount);

    if (mount.getAttribute('data-kind') === 'show' && page.template) {
      root.render(<TemplateDetail page={page as TemplatePage} />);
    } else {
      root.render(<TemplateLibrary page={page} />);
    }
  }
}
