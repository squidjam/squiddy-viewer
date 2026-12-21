(() => {
  'use strict';

  const palettes = [
    'classic', 'antique', 'arcade', 'cyberpunk', 'fantasy', 'frutiger-aero',
    'frutiger-kawaii', 'glass', 'holo', 'neumorphic', 'persona-5', 'steampunk', 'vaporwave',
  ];
  const root = document.documentElement;
  const select = document.querySelector('#themeSelect');
  if (!select) return;

  const setPalette = (palette, persist = false) => {
    const selected = palettes.includes(palette) ? palette : 'classic';
    root.dataset.palette = selected;
    select.value = selected;
    if (persist) {
      try { localStorage.setItem('squiddy-viewer-palette', selected); } catch {}
    }
  };

  setPalette(root.dataset.palette || 'classic');
  select.addEventListener('change', () => setPalette(select.value, true));
})();