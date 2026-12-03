const T = '/home/administrator/Documents/hrms/hcms/docs/presentations/peopleos/tools/node_modules/';
const pptxgen = require(T + 'pptxgenjs');
(async () => {
  const p = new pptxgen(); p.layout = 'LAYOUT_WIDE';
  for (let i = 1; i <= 2; i++) {
    const s = p.addSlide();
    s.addText('Contents', { x: 1, y: 1, w: 2, h: 0.5, color: 'FFFFFF', hyperlink: { slide: 1, tooltip: 'Back' }, objectName: 'Nav Home', isTextBox: true });
  }
  await p.writeFile({ fileName: __dirname + '/probe.pptx' });
})();
