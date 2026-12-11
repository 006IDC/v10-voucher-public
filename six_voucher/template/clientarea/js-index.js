(() => {
  'use strict';

  async function request(method, path, data) {
    const response = await Axios({method, url: '/six_voucher_basic/' + path,
      ...(method === 'get' ? {params: data} : {data})});
    const result = response.data;
    if (Number(result.status) !== 200) throw new Error(result.msg || '操作失败');
    return result.data;
  }

  function mount() {
    if (!document.querySelector('#voucher-client')) return;
    const components = {};
    if (typeof asideMenu !== 'undefined') components.asideMenu = asideMenu;
    if (typeof topMenu !== 'undefined') components.topMenu = topMenu;
    Vue.prototype.lang = window.lang || {};
    new Vue({
      el: '#voucher-client',
      components,
      data: {vouchers: [], status: 'available', page: 1, limit: 20, total: 0, cart: [], version: '', voucher: '', positions: [], order: null, busy: false, error: ''},
      computed: {
        usable() {
          const now = Date.now() / 1000;
          return this.vouchers.filter(row => row.state === 'available' && !row.active_order_id && Number(row.start_at) <= now && Number(row.end_at) > now);
        }
      },
      created() { this.load(); },
      methods: {
        async load() {
          this.error = '';
          this.voucher = '';
          this.positions = [];
          try {
            const data = await request('get', 'available', {page: this.page, limit: this.limit, status: this.status});
            this.vouchers = data.vouchers.list;
            this.total = data.vouchers.total;
            this.cart = data.cart;
            this.version = data.cart_version;
          } catch (error) {
            this.vouchers = [];
            this.cart = [];
            this.version = '';
            this.error = error.response?.data?.msg || error.message;
          }
        },
        async turn(delta) {
          const next = this.page + delta;
          if (next < 1 || next > Math.ceil(this.total / this.limit)) return;
          this.page = next;
          await this.load();
        },
        async filter() { this.page = 1; await this.load(); },
        state(row) {
          return {available: '可用', upcoming: '未开始', expired: '已过期',
            reserved: '待付款订单', used: '已使用', unavailable: '待核对'}[row.state] || '待核对';
        },
        date(value) { return new Date(Number(value) * 1000).toLocaleString(); },
        async checkout() {
          if (this.busy || !this.voucher || !this.positions.length ||
              !window.confirm('为选中的商品创建待付款订单？')) return;
          this.busy = true;
          this.error = '';
          this.order = null;
          try {
            this.order = await request('post', 'checkout', {
              grant_id: this.voucher, cart_version: this.version, positions: this.positions
            });
            await this.load();
          } catch (error) { this.error = error.response?.data?.msg || error.message; }
          finally { this.busy = false; }
        }
      }
    });
  }

  if (document.readyState === 'complete') mount();
  else window.addEventListener('load', mount, {once: true});
})();
