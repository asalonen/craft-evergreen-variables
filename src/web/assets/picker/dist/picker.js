/**
 * Loads the variables and renders the list that editors pick from.
 */
window.EvergreenVariables = (() => {
  const t = (message, params) => Craft.t('evergreen-variables', message, params);

  /** @type {Map<string, {promise: Promise, groups: ?Array, byKey: Map, failed: boolean}>} */
  const sites = new Map();
  const listeners = new Set();

  // `{var:phone@2:value||fallback}` and `{var:phone:value}` show the same variable
  const tokenKey = (token) => token.replace(/ *\|\|[^}]*/, '').replace(/@[^:}|]+/, '');

  function load(siteId, force = false) {
    const key = String(siteId ?? '');
    if (sites.has(key) && !force) {
      return sites.get(key).promise;
    }

    const site = {groups: sites.get(key)?.groups ?? null, byKey: sites.get(key)?.byKey ?? new Map(), failed: false};
    site.promise = Craft.sendActionRequest('GET', 'evergreen-variables/picker', {
      params: siteId ? {siteId} : {},
    })
      .then(({data}) => {
        site.groups = data.groups;
        site.byKey = new Map();
        for (const group of data.groups) {
          for (const item of group.items) {
            site.byKey.set(item.token, item);
            if (item.linkToken) {
              site.byKey.set(item.linkToken, item);
            }
          }
        }
      })
      .catch(() => {
        site.failed = true;
        sites.delete(key);
      })
      .finally(() => listeners.forEach((listener) => listener(key)));
    sites.set(key, site);
    return site.promise;
  }

  function find(token, siteId) {
    return sites.get(String(siteId ?? ''))?.byKey.get(tokenKey(token)) ?? null;
  }

  function isLoaded(siteId) {
    return !!sites.get(String(siteId ?? ''))?.groups;
  }

  function refreshAll() {
    return Promise.all([...sites.keys()].map((key) => load(key || null, true)));
  }

  function openEditor(item, siteId) {
    if (!item?.editable) {
      return;
    }
    const slideout = Craft.createElementEditor(api.elementType, {
      elementId: item.id,
      siteId: siteId ?? undefined,
    });
    slideout.on('submit', refreshAll);
  }

  function el(tag, attributes = {}, ...children) {
    const node = document.createElement(tag);
    for (const [name, value] of Object.entries(attributes)) {
      node.setAttribute(name, value);
    }
    node.append(...children);
    return node;
  }

  /**
   * Renders the searchable list.
   *
   * @param {HTMLElement} container
   * @param {{siteId: ?number, onPick: function(string), onClose: function()}} options
   */
  function createPicker(container, {siteId, onPick, onClose}) {
    const search = el('input', {
      type: 'text',
      class: 'text fullwidth evergreen-picker__search',
      placeholder: t('Search variables'),
      'aria-label': t('Search variables'),
      autocomplete: 'off',
    });
    const list = el('div', {class: 'evergreen-picker__list'});
    container.replaceChildren(el('div', {class: 'evergreen-picker'}, search, list));

    const note = (text) => list.replaceChildren(el('p', {class: 'evergreen-picker__note'}, text));

    function render() {
      const groups = sites.get(String(siteId ?? ''))?.groups;
      if (!groups) {
        note(t('Couldn’t load the variables.'));
        return;
      }

      const query = search.value.trim().toLowerCase();
      const nodes = [];

      for (const group of groups) {
        const items = group.items.filter((item) =>
          [item.label, item.token, item.preview, group.name].some((text) => text.toLowerCase().includes(query))
        );
        if (!items.length) {
          continue;
        }
        if (group.name) {
          nodes.push(el('h3', {class: 'evergreen-picker__group'}, group.name));
        }
        for (const item of items) {
          const button = el(
            'button',
            {type: 'button', class: 'evergreen-picker__item'},
            el('span', {class: 'evergreen-picker__label'}, item.label),
            el('span', {class: 'evergreen-picker__preview'}, item.preview)
          );
          button.addEventListener('click', () => onPick(item.token));
          const row = el('div', {class: 'evergreen-picker__row'}, button);
          if (item.linkToken) {
            const link = el(
              'button',
              {
                type: 'button',
                class: 'evergreen-picker__link',
                'aria-label': t('Insert {name} as a link', {name: item.label}),
              },
              t('as link')
            );
            link.addEventListener('click', () => onPick(item.linkToken));
            row.append(link);
          }
          nodes.push(row);
        }
      }

      if (nodes.length) {
        list.replaceChildren(...nodes);
      } else {
        note(query ? t('Nothing matches your search.') : t('There are no variables yet.'));
      }
    }

    container.firstChild.addEventListener('keydown', (ev) => {
      // Keep the rich text editor and Craft from acting on keys meant for the list
      ev.stopPropagation();

      if (ev.key === 'Escape') {
        ev.preventDefault();
        onClose();
        return;
      }

      const items = [...list.querySelectorAll('.evergreen-picker__item')];
      if (ev.key === 'Enter' && ev.target === search) {
        ev.preventDefault();
        items[0]?.click();
        return;
      }

      if (ev.key === 'ArrowDown' || ev.key === 'ArrowUp') {
        ev.preventDefault();
        const current = items.indexOf(document.activeElement.closest('.evergreen-picker__row')?.firstChild);
        const next = current + (ev.key === 'ArrowDown' ? 1 : -1);
        (next < 0 ? search : items[Math.min(next, items.length - 1)])?.focus();
      }
    });

    search.addEventListener('input', render);
    if (isLoaded(siteId)) {
      render();
    } else {
      note('…');
      load(siteId).then(render);
    }

    return {focus: () => search.focus()};
  }

  function initPlainTextField(id, siteId) {
    const field = document.getElementById(id);
    const input = field?.querySelector('input[type="text"], textarea');
    const button = field?.querySelector('.evergreen-field__btn');
    if (!input || !button) {
      return;
    }

    // Without a cursor position from the editor, add to the end
    let hasCursor = false;
    input.addEventListener('focus', () => (hasCursor = true), {once: true});

    button.addEventListener('click', () => {
      const body = document.createElement('div');
      const hud = new Garnish.HUD(button, $(body), {hudClass: 'hud evergreen-hud', showOnInit: false});
      hud.on('hide', () => hud.destroy());

      const picker = createPicker(body, {
        siteId,
        onPick: (token) => {
          hud.hide();
          if (!hasCursor) {
            input.setSelectionRange(input.value.length, input.value.length);
          }
          input.focus();
          // Deprecated, but the only way that keeps the field’s undo history
          if (!document.execCommand('insertText', false, token)) {
            input.setRangeText(token, input.selectionStart, input.selectionEnd, 'end');
            input.dispatchEvent(new Event('input', {bubbles: true}));
          }
          input.dispatchEvent(new Event('change', {bubbles: true}));
        },
        onClose: () => {
          hud.hide();
          button.focus();
        },
      });
      hud.show();
      picker.focus();
    });
  }

  const api = {
    elementType: null,
    createPicker,
    find,
    initPlainTextField,
    isLoaded,
    load,
    openEditor,
    onChange: (listener) => {
      listeners.add(listener);
      return () => listeners.delete(listener);
    },
  };

  return api;
})();
