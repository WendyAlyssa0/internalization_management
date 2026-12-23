/* Script for public/website.php */
/* The "I am a..." audience buttons are built by website.js. Swap any emoji
   in them for the matching line icon (graduation cap / board / ID badge). */
(function () {
  const EMOJI = /[\u{1F300}-\u{1FAFF}\u{2300}-\u{23FF}\u{2600}-\u{27BF}\u{2B00}-\u{2BFF}\u{FE0F}\u{200D}]/gu;
  function iconFor(chip) {
    const t = (chip.dataset.audience || chip.getAttribute('href') || chip.textContent || '').toLowerCase();
    if (/non.?teach|staff|personnel/.test(t)) return 'staff';
    if (/faculty|teacher/.test(t)) return 'teacher';
    return 'cap';
  }
  function fixChip(chip) {
    if (chip.dataset.icon === '1') return;
    // drop elements that hold only an emoji, and strip emoji from text
    chip.querySelectorAll('*').forEach(el => {
      if (!el.children.length && el.textContent.trim() && el.textContent.replace(EMOJI, '').trim() === '') el.remove();
    });
    const walker = document.createTreeWalker(chip, NodeFilter.SHOW_TEXT);
    const texts = []; while (walker.nextNode()) texts.push(walker.currentNode);
    texts.forEach(n => { if (EMOJI.test(n.nodeValue)) n.nodeValue = n.nodeValue.replace(EMOJI, '').replace(/^\s+/, ''); EMOJI.lastIndex = 0; });
    chip.insertAdjacentHTML('afterbegin', ic(iconFor(chip)));
    chip.dataset.icon = '1';
  }
  function run() { document.querySelectorAll('.audience-chip').forEach(fixChip); }
  run();
  document.addEventListener('DOMContentLoaded', run);
  new MutationObserver(run).observe(document.body, { childList: true, subtree: true });
})();
