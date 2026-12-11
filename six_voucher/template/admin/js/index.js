(() => {
  'use strict';

  async function request(method, path, data) {
    const response = await Axios({method, url: '/six_voucher_basic/' + path,
      ...(method === 'get' ? {params: data} : {data})});
    const result = response.data;
    if (Number(result.status) !== 200) throw new Error(result.msg || '操作失败');
    return result.data;
  }

  const notify = error => error.response?.data?.msg || error.message;
  function mount() {
    if (!document.querySelector('#voucher-admin')) return;
    new Vue({
      el: '#voucher-admin',
      data: {
        program: {title: '', amount: '', start: '', end: '', products: ''},
        grant: {program: '', client: ''}, programs: [], page: 1, limit: 20, total: 0,
        keyword: '', status: 'all', busy: false, error: '', notice: ''
      },
      async created() {
        try { await this.refresh(); }
        catch (error) { this.error = notify(error); }
      },
      methods: {
        async refresh() {
          const result = await request('get', 'programs', {page: this.page, limit: this.limit, keyword: this.keyword, status: this.status});
          this.programs = result.list;
          this.total = result.total;
        },
        async search() { this.page = 1; await this.refresh(); },
        async turn(delta) {
          const next = this.page + delta;
          if (next < 1 || next > Math.ceil(this.total / this.limit)) return;
          this.page = next;
          await this.refresh();
        },
        range(row) {
          return [row.start_at, row.end_at].map(time => new Date(Number(time) * 1000).toLocaleString()).join(' 至 ');
        },
        state(row) { return {active: '进行中', upcoming: '未开始', expired: '已过期'}[row.state] || '待核对'; },
        async create() {
          if (this.busy) return;
          this.busy = true;
          this.error = this.notice = '';
          try {
            const input = this.program;
            const result = await request('post', 'programs', {
              title: input.title, amount: input.amount,
              start_at: new Date(input.start).getTime() / 1000, end_at: new Date(input.end).getTime() / 1000,
              product_ids: input.products ? input.products.split(/[,，]/).map(item => item.trim()) : []
            });
            this.page = 1;
            await this.refresh();
            this.grant.program = result.id;
            this.notice = '已创建代金券。';
          } catch (error) { this.error = notify(error); }
          finally { this.busy = false; }
        },
        async issue() {
          if (this.busy) return;
          this.busy = true;
          this.error = this.notice = '';
          try {
            const result = await request('post', 'programs/' + this.grant.program + '/issue', {client_id: this.grant.client});
            this.notice = '已发放，领用编号 #' + result.id;
          } catch (error) { this.error = notify(error); }
          finally { this.busy = false; }
        }
      }
    });
  }

  if (document.readyState === 'complete') mount();
  else window.addEventListener('load', mount, {once: true});
})();
