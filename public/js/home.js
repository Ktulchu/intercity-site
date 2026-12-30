'use strict';

if (window.Vue && document.getElementById('home-access')) {
  new window.Vue({
    el: '#home-access',
    data: {active: 'private'},
    methods: {
      onTabKeydown(event) {
        if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
        event.preventDefault();
        this.active = event.key === 'Home' ? 'private' : event.key === 'End' ? 'business' : this.active === 'private' ? 'business' : 'private';
        this.$nextTick(() => document.getElementById(this.active + '-tab').focus());
      }
    }
  });
}
