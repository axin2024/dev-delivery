'use strict';

const incidentNumber = (name, label) => [name, label, 'number'];
const incidentText = (name, label) => [name, label, 'text'];
const incidentDate = (name, label) => [name, label + '（UTC）', 'datetime-local'];
const incidentReference = incidentText('reference', '业务编号');
const incidentRole = () => state.actor.roles.includes('release_manager');
const incidentPhases = {investigating:'排查中', mitigated:'已缓解', restored:'已恢复'};
const incidentImpacts = {errors:'部分请求失败', slow:'响应变慢', unavailable:'服务不可用', normal:'运行正常'};

function incidentForm(title, fields, save) {
  return trainEditor(title, fields, values => {
    const input = Object.fromEntries(values);
    for (const [name,,type] of fields) {
      if (type === 'number') input[name] = Number(input[name]);
      if (type === 'datetime-local') input[name] = input[name].slice(0,16) + ':00Z';
    }
    return save(input);
  });
}

async function incidentBoard() {
  const graph = await call(projectPath('/release-services'));
  const nav = $('incident-nav');
  nav.replaceChildren(actionButton('全部事故', () => incidentList(false)), actionButton('我的交班清单', () => incidentList(true)));
  for (const service of graph.services) {
    nav.append(actionButton(service.name + '值班表', () => incidentRoster(service)));
  }
  $('incident-board').hidden = false;
  await incidentList(false);
}

async function incidentRoster(service) {
  const base = '/release-services/' + service.service_id;
  const [shifts, envs] = await Promise.all([trainPages(base + '/duty'), trainPages('/environments')]);
  const area = $('incident-roster');
  area.replaceChildren(textNode('h3', service.name + '值班表'));
  const manage = incidentRole() || service.owner_id === state.actor.account_id;
  const fields = [incidentNumber('officer_id','值班人账号 ID'),incidentDate('starts_at','开始'),incidentDate('ends_at','结束')];
  const editor = (name, suffix) => incidentForm(name, fields, async input => {
    await call(projectPath(base + suffix), 'POST', input);
    await incidentRoster(service);
  });
  if (!shifts.length) area.append(textNode('p','尚未安排班次。'));
  if (manage) area.append(editor('新增班次', '/duty'));
  for (const shift of shifts) {
    area.append(textNode('h4', '#' + shift.id + ' ' + shift.name), textNode('p', trainTime(shift.starts_at) + ' 至 ' + trainTime(shift.ends_at)));
    for (const sub of shift.delegations) area.append(textNode('p','代理人 ' + sub.name + '，' + trainTime(sub.starts_at) + ' 至 ' + trainTime(sub.ends_at)));
    if (manage) area.append(editor('安排班次 #' + shift.id + ' 的代理', '/duty/' + shift.id + '/delegations'));
  }
  if (manage && envs.length) {
    const config = incidentForm('配置告警接收凭据', [
      ['environment','环境','select',envs.map(e => [e.id,e.name])], incidentNumber('revision','当前凭据版本（首次为 0）')
    ], async input => {
      const result = await call(projectPath(base + '/alert-sources/' + input.environment),'POST',{revision:input.revision});
      output.replaceChildren(textNode('p','版本 ' + result.revision + ' · POST ' + result.path),copyableValue('一次性接收凭据',result.bearer_token,'复制凭据'));
      config.querySelector('[name=revision]').value = result.revision;
    });
    config.querySelector('[name=revision]').min = '0';
    config.querySelector('[name=revision]').value = '0';
    const output = document.createElement('div');
    area.append(config,output);
  }
}

async function incidentList(handover) {
  const items = await trainPages('/incidents' + (handover ? '/handover' : ''));
  const area = $('incident-list');
  area.replaceChildren(textNode('h3',handover ? '我的交班清单' : '全部事故'));
  $('incident-detail').replaceChildren();
  if (!items.length) area.append(textNode('p',handover ? '当前班次没有待交接的事故。' : '尚未收到告警。'));
  for (const i of items) area.append(actionButton('#' + i.id + ' ' + i.service + ' · ' + i.environment + ' · ' + i.alert_count + ' 条告警 · ' +
    (i.recovered_at ? '已恢复' : '处置中'), () => incidentDetail(i.id)));
}

function incidentNoticeForm(audience, recovered, submit) {
  const fields = [incidentReference];
  if (!recovered) fields.push(['phase','处置阶段','select',Object.entries(incidentPhases).slice(0,2)],
    ['impact_type','服务影响','select',Object.entries(incidentImpacts).slice(0,3)],incidentDate('next_update','下次更新'));
  if (audience === 'internal') fields.push(['internal_note','内部记录','textarea'],incidentText('attachment_ref','附件编号（选填）'));
  const form = incidentForm(audience === 'internal' ? '添加内部记录' : '发布公开公告', fields, data => {
    if (!data.attachment_ref) delete data.attachment_ref;
    return submit('/notices','POST',recovered ? {...data,audience,phase:'restored',impact_type:'normal'} : {...data,audience});
  });
  if (audience === 'internal') form.querySelector('[name=attachment_ref]').required = false;
  return form;
}

async function incidentDetail(id) {
  const path = projectPath('/incidents/' + id);
  const incident = await call(path);
  const area = $('incident-detail');
  const submit = async (suffix,method,input) => {
    await call(path + suffix,method,input);
    await incidentDetail(id);
  };
  const form = (title,suffix,method,fields) => incidentForm(title,fields,data => submit(suffix,method,data));
  area.replaceChildren(textNode('h3','事故 #' + id + ' · ' + incident.service_name),
    textNode('p',incident.environment_name + ' · ' + incident.fingerprint + ' · 首次告警 ' + trainTime(incident.first_seen)),
    textNode('p',incident.impact_statement || '等待指挥人确认影响'));
  if (!incident.recovered_at) {
    area.append(actionButton('值班员接手', () => submit('/acknowledge','POST',{})));
    if (incidentRole()) area.append(form('确认影响范围','/impact','PUT',[['impact','影响说明','textarea']]));
  } else {
    area.append(textNode('p','恢复于 ' + trainTime(incident.recovered_at) + '，影响 ' + incident.duration_seconds + ' 秒'));
  }
  area.append(textNode('h4','发生时的依赖与实际版本'));
  if (incident.confirmed_impact) area.append(textNode('p','确认人 #' + incident.confirmed_impact.actor_id + ' · ' + trainTime(incident.confirmed_impact.occurred_at)));
  if (incident.confirmed_impact?.details.snapshot && incident.confirmed_impact.details.snapshot.as_of !== incident.impact_snapshot.as_of) {
    const historic = document.createElement('details');
    historic.append(textNode('summary','查看确认时的影响范围'),textNode('pre',JSON.stringify(incident.confirmed_impact.details.snapshot,null,2)));
    area.append(historic);
  }
  for (const node of incident.impact_snapshot.services) {
    area.append(textNode('p','服务 #' + node.service_id + ' · 上游 ' + (node.upstream_ids.join('、') || '无') +
      ' · 负责人 #' + node.owner_id),textNode('code',node.deployment ? JSON.stringify(node.deployment.runtime) : '当时未取得部署回执'));
    for (const version of Object.values(node.node_versions || {})) area.append(textNode('p',version.node + ' · ' + (version.digest || '已卸载')));
  }
  if (incidentRole() && !incident.recovered_at && incident.impact_confirmed_by) {
    const choices = incident.impact_snapshot.services.map(s => [s.service_id,'服务 #' + s.service_id]);
    if (!choices.some(([n]) => n === incident.service_id)) choices.push([incident.service_id,incident.service_name]);
    area.append(incidentForm('冻结服务',[['service','服务','select',choices],incidentNumber('recovery_owner','恢复负责人账号 ID'),incidentText('reason','冻结原因')],
      data => submit('/services/' + data.service + '/freeze','POST',data)));
  }
  for (const freeze of incident.freezes) {
    const target = '/services/' + freeze.service_id;
    area.append(textNode('h4','服务 #' + freeze.service_id + ' · ' + (incident.recovered_at ? '已解除冻结' : '发布冻结中')),
      textNode('p',freeze.reason + ' · 恢复负责人 #' + freeze.recovery_owner));
    if (!incident.recovered_at && [freeze.recovery_owner,incident.impact_snapshot.services.find(s => s.service_id === freeze.service_id)?.owner_id].includes(state.actor.account_id)) {
      area.append(form('提交紧急修复',target + '/hotfix','POST',[incidentNumber('artifact_id','制品 ID'),incidentText('digest','制品 SHA-256'),incidentText('commit_sha','提交 SHA')]));
    }
  }
  for (const fix of incident.hotfixes) {
    area.append(textNode('p','制品 #' + fix.artifact_id + ' · ' + (fix.approved_by ? '已批准' : '等待独立审批')),trainDigest('提交',fix.commit_sha));
    if (incidentRole() && !incident.recovered_at && !fix.approved_by && fix.proposed_by !== state.actor.account_id) {
      area.append(incidentForm('批准制品 #' + fix.artifact_id,[incidentText('reason','审批理由')], data =>
        submit('/services/' + fix.service_id + '/approve-hotfix','POST',{...data,artifact_id:fix.artifact_id,digest:fix.digest,commit_sha:fix.commit_sha})));
    }
  }
  if (incidentRole() && incident.freezes.length && !incident.recovered_at) area.append(form('核验健康窗口并恢复','/restore','POST',[incidentText('reason','恢复依据')]));
  if (incident.recovery) {
    area.append(textNode('h4','恢复核验'));
    for (const proof of incident.recovery.evidence) area.append(textNode('p','服务 #' + proof.service_id + ' · 部署 ' + proof.observed.deployment_id),
      ...proof.windows.map(w => textNode('p',trainTime(w.window_end) + ' · ' + w.samples.requests + ' 个请求 · ' + w.samples.errors + ' 个错误')));
  }
  area.append(textNode('h4','公告记录'));
  for (const n of incident.notices) area.append(textNode('p',(n.audience === 'internal' ? '内部' : '公开') + ' · ' + incidentPhases[n.phase] + ' · ' + incidentImpacts[n.impact_type] +
    (n.internal_note ? ' · ' + n.internal_note : '') + (n.attachment_ref ? ' · ' + n.attachment_ref : '')));
  if (incident.public_id) {
    const link = textNode('a','查看公开服务状态');
    link.href = '/status/' + incident.public_id;
    area.append(link);
  }
  if (incidentRole() && incident.impact_confirmed_by) {
    area.append(incidentNoticeForm('internal',incident.recovered_at,submit),incidentNoticeForm('public',incident.recovered_at,submit));
  }
  if (incident.recovered_at && incidentRole()) area.append(form('新增复盘跟办','/followups','POST',[incidentReference,incidentText('title','跟办事项'),
    incidentNumber('owner_id','责任人账号 ID'),incidentDate('due_at','截止')]));
  for (const task of incident.followups) {
    area.append(textNode('p','#' + task.id + ' ' + task.title + ' · 责任人 #' + task.owner_id + ' · ' + trainTime(task.due_at) +
      (task.verified_build ? ' · 已验证构建 #' + task.verified_build : ' · 待验证')));
    if (task.owner_id === state.actor.account_id && !task.verified_build) area.append(form('验证跟办 #' + task.id,'/followups/' + task.id + '/verify','POST',[incidentNumber('build_id','通过的构建 ID')]));
    if (task.verified_build) area.append(actionButton('查看验证构建 #' + task.verified_build,async () => {
      await viewSnapshot(task.repository_id,task.snapshot_id,true);
      const record = $('snapshot-detail').querySelector('[data-build-id="' + task.verified_build + '"]');
      if (record) { record.open = true; record.querySelector('summary').focus(); }
    }));
  }
  area.append(textNode('h4','原始告警'));
  const appendEvents = page => {
    for (const e of page.events) {
      const detail = document.createElement('details');
      detail.append(textNode('summary',trainTime(e.occurred_at) + ' · ' + e.event_key),textNode('pre',JSON.stringify(e.raw_event,null,2)));
      area.append(detail);
    }
    if (page.next_after) {
      const more = actionButton('加载更多告警',async () => {const next = await call(path + '?after=' + page.next_after); more.remove(); appendEvents(next);});
      area.append(more);
    }
  };
  appendEvents(incident);
}

$('open-incidents').addEventListener('click',() => run(incidentBoard));
