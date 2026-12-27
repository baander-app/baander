(() => {
  // The button appears only where it can work: a page without scripts, or a browser that keeps the
  // clipboard to itself, still shows the command to select.
  if (!navigator.clipboard?.writeText) return;
  for (const block of document.querySelectorAll('[data-copy]')) {
    const button = block.querySelector('[data-copy-button]');
    const status = block.querySelector('[data-copy-status]');
    const command = block.querySelector('code');
    if (!button || !status || !command) continue;
    let reset;
    // The name a screen reader says starts with the word on the button.
    const label = (word) => {
      button.textContent = word;
      button.setAttribute('aria-label', `${word} the install command`);
    };
    const say = (word, message) => {
      clearTimeout(reset);
      label(word);
      status.textContent = message;
      reset = setTimeout(() => {
        label('Copy');
        status.textContent = '';
      }, 4000);
    };
    button.addEventListener('click', () => {
      navigator.clipboard.writeText(command.textContent).then(
        () => say('Copied', 'The command is on the clipboard.'),
        () => {
          getSelection()?.selectAllChildren(command);
          say('Selected', 'The browser did not allow copying. The command is selected.');
        },
      );
    });
    label('Copy');
    button.hidden = false;
  }
})();
