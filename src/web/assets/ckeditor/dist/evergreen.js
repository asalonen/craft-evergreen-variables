import {Plugin, View, Widget, createDropdown, toWidget, viewToModelPositionOutsideModelElement} from 'ckeditor5';

const MODEL = 'evergreenVariable';
const TAG = 'evergreen-variable';
const ICON =
  '<svg viewBox="0 0 20 20" xmlns="http://www.w3.org/2000/svg"><path d="M7.5 2.5v1.6c-1.3 0-1.7.5-1.7 1.7v2c0 1.1-.4 1.8-1.3 2.2.9.4 1.3 1.1 1.3 2.2v2c0 1.2.4 1.7 1.7 1.7v1.6c-2.4 0-3.4-1-3.4-3.1v-2.2c0-1-.4-1.4-1.6-1.4V9.2c1.2 0 1.6-.4 1.6-1.4V5.6c0-2.1 1-3.1 3.4-3.1Zm5 0c2.4 0 3.4 1 3.4 3.1v2.2c0 1 .4 1.4 1.6 1.4v1.6c-1.2 0-1.6.4-1.6 1.4v2.2c0 2.1-1 3.1-3.4 3.1v-1.6c1.3 0 1.7-.5 1.7-1.7v-2c0-1.1.4-1.8 1.3-2.2-.9-.4-1.3-1.1-1.3-2.2v-2c0-1.2-.4-1.7-1.7-1.7V2.5Z"/><circle cx="10" cy="10" r="1.6"/></svg>';

const ANY_TOKEN = /\{(?:var|globalset|entry):[^{}@:|]+(?:@[^{}:|]+)?(?::[^{}| ]+)?(?: *\|\| *[^{}]+)?\}/g;

/**
 * Shows reference tags such as `{var:phone:value}` as chips with the current value. The stored content keeps the tags.
 */
export class EvergreenVariables extends Plugin {
  static get pluginName() {
    return 'EvergreenVariables';
  }

  static get requires() {
    return [Widget];
  }

  init() {
    const {editor} = this;
    this.siteId = editor.config.get('elementSiteId') ?? null;
    this.store = window.EvergreenVariables;
    this.labels = new Set();

    editor.model.schema.register(MODEL, {
      inheritAllFrom: '$inlineObject',
      allowAttributes: ['token'],
    });

    this.defineConverters();
    this.defineButton();

    editor.editing.mapper.on(
      'viewToModelPosition',
      viewToModelPositionOutsideModelElement(editor.model, (element) => element.hasClass('evergreen-chip'))
    );

    // Enter does for the keyboard what a double-click does for the mouse
    editor.editing.view.document.on(
      'enter',
      (evt, data) => {
        const element = editor.model.document.selection.getSelectedElement();
        const item = element?.is('element', MODEL) && this.store.find(element.getAttribute('token'), this.siteId);
        if (item?.editable && !editor.isReadOnly) {
          data.preventDefault();
          evt.stop();
          this.store.openEditor(item, this.siteId);
        }
      },
      {priority: 'highest', context: '$capture'}
    );

    this.unsubscribe = this.store.onChange(() => this.refreshLabels());

    editor.on('ready', () => {
      editor.editing.view.getDomRoot()?.addEventListener('dblclick', (ev) => {
        const token = ev.target.closest?.('.evergreen-chip')?.dataset.token;
        if (token && !editor.isReadOnly) {
          this.store.openEditor(this.store.find(token, this.siteId), this.siteId);
        }
      });
    });

    // CKEditor waits for this before it reads the content
    return this.store.load(this.siteId);
  }

  destroy() {
    this.unsubscribe?.();
    super.destroy();
  }

  defineConverters() {
    const {conversion, data, model} = this.editor;

    // Stored HTML → editor: split the tags out of the text around them
    conversion.for('upcast').add((dispatcher) => {
      dispatcher.on('text', (evt, conversionData, api) => this.upcastText(conversionData, api), {priority: 'high'});
    });

    // Chips copied from another field
    conversion.for('upcast').elementToElement({
      view: TAG,
      model: (viewElement, {writer}) => {
        const token = viewElement.getChild(0)?.data;
        return token ? writer.createElement(MODEL, {token}) : null;
      },
      converterPriority: 'high',
    });

    conversion.for('editingDowncast').elementToElement({
      model: MODEL,
      view: (element, {writer}) => {
        const plugin = this;
        const token = element.getAttribute('token');
        const chip = writer.createContainerElement('span', {class: 'evergreen-chip', 'data-token': token});
        const label = writer.createUIElement('span', {}, function (domDocument) {
          const dom = this.toDomElement(domDocument);
          plugin.labels.add(dom);
          plugin.renderLabel(dom, token);
          return dom;
        });
        writer.insert(writer.createPositionAt(chip, 0), label);
        return toWidget(chip, writer, {label: () => this.describe(token)});
      },
    });

    // Editor → stored HTML: the wrapper is removed below, which leaves only the tag
    conversion.for('dataDowncast').elementToElement({
      model: MODEL,
      view: (element, {writer}) => {
        const wrapper = writer.createContainerElement(TAG);
        writer.insert(writer.createPositionAt(wrapper, 0), writer.createText(element.getAttribute('token')));
        return wrapper;
      },
    });

    // Otherwise the spaces next to a variable would be stored as non-breaking ones
    data.htmlProcessor.domConverter.inlineObjectElements.push(TAG);

    data.on(
      'get',
      (evt) => {
        evt.return = evt.return?.replace(new RegExp(`</?${TAG}>`, 'g'), '');
      },
      {priority: 'lowest'}
    );
  }

  upcastText(conversionData, {consumable, schema, writer}) {
    const {viewItem} = conversionData;
    const text = viewItem.data;
    const tokens = [...text.matchAll(ANY_TOKEN)].filter(([token]) => this.isKnown(token));

    if (!tokens.length || !consumable.test(viewItem)) {
      return;
    }

    let position = conversionData.modelCursor;
    if (!schema.checkChild(position, MODEL)) {
      if (!schema.checkChild(position, 'paragraph')) {
        // E.g. a code block, where the tag stays as text
        return;
      }
      const paragraph = writer.createElement('paragraph');
      writer.insert(paragraph, position);
      position = writer.createPositionAt(paragraph, 0);
    }

    consumable.consume(viewItem);
    const start = position;
    const insert = (node) => {
      writer.insert(node, position);
      position = position.getShiftedBy(node.offsetSize);
    };

    let offset = 0;
    for (const match of tokens) {
      if (match.index > offset) {
        insert(writer.createText(text.slice(offset, match.index)));
      }
      insert(writer.createElement(MODEL, {token: this.normalize(match[0])}));
      offset = match.index + match[0].length;
    }
    if (offset < text.length) {
      insert(writer.createText(text.slice(offset)));
    }

    conversionData.modelRange = writer.createRange(start, position);
    conversionData.modelCursor = position;
  }

  /**
   * Entry tags are only turned into chips if the entry was made available in the settings.
   */
  isKnown(token) {
    return !token.startsWith('{entry:') || !!this.store.find(token, this.siteId);
  }

  /**
   * Adds the `value` attribute to variables typed without one.
   */
  normalize(token) {
    return token.replace(/^(\{var:\w+(?:@[^:}|]+?)?)( *\|\||\})/, '$1:value$2');
  }

  describe(token) {
    const item = this.store.find(token, this.siteId);
    return item ? `${item.label}: ${item.preview}` : token;
  }

  renderLabel(dom, token) {
    const item = this.store.find(token, this.siteId);
    const missing = !item && token.startsWith('{var:') && this.store.isLoaded(this.siteId);
    const title = [item ? `${item.label} ${token}` : token];

    if (missing) {
      title.push(Craft.t('evergreen-variables', 'This variable doesn’t exist.'));
    } else if (item?.editable) {
      title.push(Craft.t('evergreen-variables', 'Double-click or press Enter to edit.'));
    }

    dom.textContent = item?.preview || token.replace(/^\{\w+:|[@:|}].*$/g, '');
    dom.title = title.join('\n');

    // The chip isn’t attached to its parent yet the first time
    queueMicrotask(() => {
      const chip = dom.closest('.evergreen-chip');
      chip?.classList.toggle('evergreen-chip--missing', missing);
      chip?.classList.toggle('evergreen-chip--link', /:link[|}]/.test(token));
    });
  }

  refreshLabels() {
    for (const dom of this.labels) {
      const chip = dom.closest('.evergreen-chip');
      if (chip?.isConnected) {
        this.renderLabel(dom, chip.dataset.token);
      } else {
        this.labels.delete(dom);
      }
    }
  }

  defineButton() {
    const {editor} = this;

    editor.ui.componentFactory.add('evergreenVariable', (locale) => {
      const dropdown = createDropdown(locale);
      const panel = new View(locale);
      panel.setTemplate({tag: 'div', attributes: {class: ['evergreen-panel']}});
      dropdown.panelView.children.add(panel);

      dropdown.buttonView.set({
        label: Craft.t('evergreen-variables', 'Insert variable'),
        icon: ICON,
        tooltip: true,
      });
      dropdown.bind('isEnabled').to(editor, 'isReadOnly', (isReadOnly) => !isReadOnly);

      dropdown.on('change:isOpen', (evt, name, isOpen) => {
        if (!isOpen) {
          return;
        }
        // Opened with the keyboard, the editor would otherwise get its focus back at the start of the text
        const {model} = editor;
        const selection = model.createSelection(model.document.selection);
        const close = () => {
          dropdown.isOpen = false;
          editor.editing.view.focus();
          model.change((writer) => writer.setSelection(selection));
        };
        const picker = this.store.createPicker(panel.element, {
          siteId: this.siteId,
          onPick: (token) => {
            close();
            this.insert(token);
          },
          onClose: close,
        });
        setTimeout(() => picker.focus());
      });

      return dropdown;
    });
  }

  insert(token) {
    const {model} = this.editor;
    model.change((writer) => {
      const attributes = Object.fromEntries(model.document.selection.getAttributes());
      if (attributes.linkHref) {
        // A link can’t contain another one
        token = token.replace(/:link(?=[ |}])/, ':value');
      }
      model.insertObject(writer.createElement(MODEL, {...attributes, token}), null, null, {setSelection: 'after'});
    });
  }
}
