const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '../six_voucher/template/clientarea/js-index.js'), 'utf8');
for (const view of ['pc', 'mobile']) {
  const html = fs.readFileSync(path.join(__dirname, `../six_voucher/template/clientarea/${view}/default/index.html`), 'utf8');
  assert.match(html, /href="\/finance\.htm"/, 'native finance link must resolve from site root');
  assert.doesNotMatch(html, /href="(?:\.\/)?[^/"#?]+\.htm"/, 'relative native page links break below /plugin/:id/');
  assert.match(html, /js-index\.js\?v=3\.0\.1-status1/, 'upgraded page must refresh its client script');
  assert.match(html, /v-model="status"/, 'client must expose voucher status filter');
}
function Vue(options) {
  assert.equal(options.el, '#voucher-client');
  assert.equal(this.lang, fixtureLang, 'native topMenu requires Vue.prototype.lang');
}
const fixtureLang = {subaccount_text56: 'Synthetic account'};
const document = {readyState: 'complete', querySelector: selector => selector === '#voucher-client' ? {} : null};
vm.runInNewContext(source, {Vue, document, window: {lang: fixtureLang}, Axios: () => {}, asideMenu: {}, topMenu: {}});
console.log('Native voucher shell language context: PASS');
