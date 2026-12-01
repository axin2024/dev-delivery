'use strict';

const phases = {investigating: '排查中', mitigated: '已缓解', restored: '已恢复'};
const impacts = {errors: '部分请求失败', slow: '响应变慢', unavailable: '服务不可用', normal: '运行正常'};
const element = id => document.getElementById('status-' + id);

async function refresh() {
  element('refresh').disabled = true;
  try {
    const response = await fetch('/api' + location.pathname, {credentials: 'omit', cache: 'no-store'});
    if (!response.ok) throw new Error(response.status === 404 ? '未找到这份公告。' : '读取失败，请刷新重试。');
    const record = await response.json();
    element('service').textContent = record.service;
    element('phase').textContent = phases[record.phase];
    element('impact').textContent = impacts[record.impact_type];
    element('next').textContent = record.next_update ? record.next_update + ' UTC' : '本次公告已结束';
    element('feedback').textContent = '';
    element('notice').hidden = false;
  } catch (error) {
    element('notice').hidden = true;
    element('feedback').textContent = error.message;
  } finally {
    element('refresh').disabled = false;
  }
}
element('refresh').addEventListener('click', refresh);
refresh();
