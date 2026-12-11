function chip(token) {
    const span = document.createElement('span');
    span.className = 'rounded bg-indigo-100 px-1 font-medium text-indigo-800';
    span.contentEditable = 'false';
    span.textContent = token;
    return span;
}

export function messageEditor(host, value, getPaths, save) {
    const field = host.querySelector('[contenteditable]');
    const popup = host.querySelector('[popover]');
    const menu = popup.querySelector('select');
    for (const part of value.split(/(\{\{\s*@?[\p{L}\p{N}_-]+(?:\.[\p{L}\p{N}_-]+)*\s*\}\})/gu)) {
        field.append(part.startsWith('{{') && part.endsWith('}}') ? chip(part) : document.createTextNode(part));
    }
    let trigger;
    function close() {
        popup.hidePopover();
        window.removeEventListener('scroll', reposition, true);
        window.removeEventListener('resize', reposition);
        trigger = null;
    }
    function reposition() {
        const anchor = trigger.getBoundingClientRect();
        const gap = 6;
        const above = anchor.top - gap;
        const below = window.innerHeight - anchor.bottom - gap;
        menu.style.maxHeight = '';
        const openAbove = popup.offsetHeight <= above || above >= below;
        menu.style.maxHeight = Math.max(24, (openAbove ? above : below) - 18) + 'px';
        popup.style.left = Math.max(8, Math.min(anchor.left, window.innerWidth - popup.offsetWidth - 8)) + 'px';
        popup.style.top = Math.max(8, openAbove ? above - popup.offsetHeight : anchor.bottom + gap) + 'px';
    }
    function choose() {
        if (!trigger || !menu.value) { return; }
        const token = chip('{{@' + menu.value + '}}');
        trigger.deleteContents();
        trigger.insertNode(token);
        field.focus();
        getSelection().collapse(token.parentNode, Array.prototype.indexOf.call(token.parentNode.childNodes, token) + 1);
        close();
        save(field.innerText);
    }
    field.addEventListener('input', event => {
        close();
        save(field.innerText);
        if (event.data !== '/') { return; }
        const selection = getSelection();
        if (selection.anchorNode?.nodeType !== Node.TEXT_NODE || !selection.anchorOffset) { return; }
        trigger = selection.getRangeAt(0).cloneRange();
        trigger.setStart(selection.anchorNode, selection.anchorOffset - 1);
        const paths = getPaths();
        menu.replaceChildren(...paths.map(path => new Option(path, path)));
        if (!paths.length) { menu.add(new Option('Нет доступных параметров', '')); }
        menu.size = Math.max(2, Math.min(6, paths.length));
        menu.selectedIndex = 0;
        popup.showPopover();
        reposition();
        window.addEventListener('scroll', reposition, true);
        window.addEventListener('resize', reposition);
    });
    field.addEventListener('keydown', event => {
        if (!trigger) { return; }
        if (event.key === 'ArrowDown') { event.preventDefault(); menu.focus(); }
        else if (event.key === 'Enter') { event.preventDefault(); choose(); }
        else if (event.key !== 'Shift') { close(); }
    });
    field.addEventListener('pointerdown', close);
    menu.addEventListener('click', choose);
    menu.addEventListener('keydown', event => {
        if (event.key === 'Enter') { event.preventDefault(); choose(); }
        if (event.key === 'Escape') { close(); field.focus(); }
    });
    host.addEventListener('focusout', event => {
        if (!host.contains(event.relatedTarget)) { close(); }
    });
}
