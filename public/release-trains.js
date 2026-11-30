'use strict';

const trainStates = {draft:'草案', frozen:'已封板', scheduled:'已预约', running:'执行中', paused:'已暂停', completed:'完成', recovered:'已恢复'};
const waveStates = {waiting:'待放量', accepted:'已受理', running:'执行中', done:'完成', failed:'失败', recovered:'已恢复'};
const targetStates = {queued:'待执行', working:'执行中', done:'已回读', unknown:'结果未知', failed:'失败'};

function trainTime(value) {
  return value ? value.slice(0,19) + ' UTC' : '暂无';
}

function trainDigest(label,value) {
  const line = copyableValue(label, value);
  line.classList.add('train-digest');
  return line;
}

function trainEditor(title, fields, save) {
  const panel = document.createElement('details');
  const form = document.createElement('form');
  panel.append(textNode('summary', title), form);
  for (const [name, caption, type, choices] of fields) {
    const label = textNode('label', caption);
    const control = document.createElement(choices ? 'select' : type === 'textarea' ? 'textarea' : 'input');
    if (choices) {
      for (const [value, text] of choices) control.add(new Option(text, String(value)));
      control.multiple = type === 'multiple';
    } else if (control.tagName === 'INPUT') {
      control.type = type;
      if (type === 'number') control.min = ['errors','threshold'].includes(name) ? '0' : '1';
      if (name==='measured') control.step='1';
    }
    control.name = name;
    control.required = type !== 'multiple';
    label.append(control);
    form.append(label);
  }
  const submit = textNode('button', title);
  form.append(submit);
  form.addEventListener('submit', e => {
    e.preventDefault();
    run(async () => {
      submit.disabled = true;
      try { await save(new FormData(form)); } finally { submit.disabled = false; }
    });
  });
  return panel;
}

async function trainPages(path) {
  const items = [];
  let after = 0;
  do {
    const page = await call(projectPath(path) + '?after=' + after);
    items.push(...page.items);
    after = page.next_after;
  } while (after);
  return items;
}

async function trainCalendar(openTrain) {
  const area = $('train-calendar');
  const current = area.querySelector('input');
  const wasOpen = area.querySelector('details')?.open ?? false;
  const panel = trainEditor('生产变更窗口日历', [['month','日历月份（UTC）','month']], () => read(month.value));
  const month = panel.querySelector('input');
  month.value = current?.value || new Date().toISOString().slice(0,7);
  panel.querySelector('button').textContent = '查看月份';
  const dates = document.createElement('div');
  dates.className = 'train-calendar-dates';
  panel.append(dates);
  area.replaceChildren(panel);

  async function read(value, after = 0) {
    const data = await call(projectPath('/release-train-calendar') + '?' + new URLSearchParams({month:value,after}));
    const [year, number] = value.split('-').map(Number);
    const days = new Date(Date.UTC(year, number, 0)).getUTCDate();
    if (!after) {
      const axis = document.createElement('div');
      axis.className = 'calendar-axis';
      axis.setAttribute('aria-hidden','true');
      for (const day of [1, 15, days]) axis.append(textNode('span', day + ' 日'));
      dates.style.setProperty('--calendar-days', days);
      dates.replaceChildren(textNode('h4', `${year} 年 ${number} 月`), axis);
      if (!data.items.length) dates.append(textNode('p','本月无已预约的生产变更。'));
    }
    for (const window of data.items) {
      const row = actionButton(window.title, () => openTrain(window.train_id));
      row.className = 'calendar-sprint';
      row.dataset.windowId = window.window_id;
      row.dataset.startsAt = window.starts_at;
      const inclusiveEnd = new Date(Date.parse(window.ends_at.slice(0,19).replace(' ','T') + 'Z') - 1).toISOString();
      const start = window.starts_at.startsWith(value) ? Number(window.starts_at.slice(8,10)) : 1;
      const end = inclusiveEnd.startsWith(value) ? Number(inclusiveEnd.slice(8,10)) : days;
      const track = document.createElement('span');
      track.className = 'calendar-track';
      track.setAttribute('aria-hidden','true');
      const bar = document.createElement('span');
      bar.style.gridColumn = `${start} / ${end + 1}`;
      track.append(bar);
      row.replaceChildren(textNode('strong',window.title),
        textNode('span',`${window.environment_name} · 窗口 #${window.window_id} · 清单修订 ${window.train_rev}`),
        textNode('span',`${trainTime(window.starts_at)} 至 ${trainTime(window.ends_at)}`),track);
      const later = [...dates.querySelectorAll('[data-starts-at]')].find(item => item.dataset.startsAt > window.starts_at);
      dates.insertBefore(row, later ?? null);
    }
    if (data.next_after !== null) {
      const more = actionButton('加载更多变更窗口', async () => {
        await read(value, data.next_after);
        more.remove();
      });
      dates.append(more);
    }
  }

  if (wasOpen) {
    panel.open = true;
    await read(month.value);
  }
  panel.addEventListener('toggle', () => {
    if (panel.open && !dates.hasChildNodes()) run(() => read(month.value));
  });
}

async function trainBoard(selected, selectedService) {
  const base = projectPath('/release-services');
  const [graph, envs, trains, repos, baselines, artifacts] = await Promise.all([
    call(base), trainPages('/environments'), trainPages('/release-trains'), trainPages('/repositories'), trainPages('/baselines'), trainPages('/artifacts')
  ]);
  const byId = new Map(graph.services.map(s => [s.service_id,s]));
  const services = $('train-services');
  const selection = textNode('p', '选择服务查看前置项和负责人。');
  selection.setAttribute('role', 'status');
  const cards = new Map();
  services.replaceChildren(selection);
  const selectService = (id) => {
    const chosen = byId.get(id);
    const direct = new Set(chosen.upstream_ids);
    const upstream = new Set(direct);
    for (const parent of upstream) {
      for (const ancestor of byId.get(parent).upstream_ids) upstream.add(ancestor);
    }
    for (const [key, {card, button, relation}] of cards) {
      const kind = key === id ? 'selected' : direct.has(key) ? 'direct' : upstream.has(key) ? 'indirect' : '';
      card.dataset.serviceRelation = kind;
      button.setAttribute('aria-pressed', String(key === id));
      relation.textContent = {selected:'当前服务',direct:'直接前置',indirect:'间接前置'}[kind] ?? '';
      relation.hidden = !kind;
    }
    selection.textContent = `${chosen.name} · 负责人 #${chosen.owner_id} · ${upstream.size ? `前置服务 ${upstream.size} 个` : '无前置服务'}`;
  };
  for (const id of graph.order) {
    const s = byId.get(id);
    const card = document.createElement('article');
    card.className = 'service-dependency';
    card.id = `catalog-service-${id}`;
    const button = actionButton(s.name, () => selectService(id));
    button.setAttribute('aria-pressed', 'false');
    const relation = textNode('span', '');
    relation.className = 'service-relation';
    relation.hidden = true;
    const title = document.createElement('h4');
    title.append(button, relation);
    const parents = s.upstream_ids.map(k => byId.get(k).name).join('、');
    card.append(title,textNode('p','负责人 #'+s.owner_id+' · '+(parents?'依赖 '+parents:'可先发布')));
    card.append(s.digest ? trainDigest('制品 SHA-256', s.digest) : textNode('p', '待负责人签名'));
    card.append(actionButton('查看服务连接', () => trainServiceConnection(base+'/'+id+'/connection', card, s)));
    cards.set(id, {card, button, relation});
    if (s.owner_id === state.actor.account_id) {
      const update = async (action, body) => {
        await call(base+'/'+id+'/'+action,'PUT',{revision:s.revision,...body});
        await trainBoard(selected, id);
        $(`catalog-service-${id}`).querySelector('h4 button').focus();
      };
      card.append(trainEditor('编辑上游服务',[['parents','选择完整上游集合','multiple',graph.services.filter(x => x.service_id!==id).map(x=>[x.service_id,x.name])]],
        f => update('dependencies',{upstream_ids:f.getAll('parents').map(Number)})));
      const upstream = card.querySelector('select');
      for (const option of upstream.options) option.selected = s.upstream_ids.includes(Number(option.value));
      const eligible = artifacts.filter(a=>a.byte_length);
      if (eligible.length) card.append(trainEditor('签署制品',[['artifact','已校验制品','select',eligible.map(a=>[a.id,a.name+' · '+a.sha256.slice(0,16)])]],
        f => { const a=eligible.find(x=>x.id===Number(f.get('artifact'))); return update('pin',{artifact_id:a.id,digest:a.sha256}); }));
    }
    services.append(card);
  }
  if (cards.has(selectedService)) selectService(selectedService);
  if (!cards.size) selection.textContent = '尚未登记服务。';
  const envList = $('train-environments');
  envList.replaceChildren();
  for (const env of envs.filter(x=>x.stage!=='development')) {
    envList.append(actionButton(env.name+' · '+env.stage, async () => {
      const url = projectPath('/environments/'+env.id+'/train-access');
      const access = await call(url);
      const details = $('train-detail');
      details.replaceChildren(textNode('h3',env.name),textNode('p','环境修订 '+access.environment_rev+' · '+(access.enabled?'已授权':'待授权')),
        textNode('p',access.nodes.map(n=>n.region+'/'+n.node).join('、')));
      if (canPlan()) details.append(trainEditor('指定环境负责人',[['owner','负责人账号 ID','number']], async f=>{
        await call(url+'/owner','PUT',{environment_rev:access.environment_rev,owner_id:Number(f.get('owner'))}); await trainBoard();
      }));
      if (access.owner_id===state.actor.account_id) {
        details.append(trainEditor('授权节点连接器',[['nodes','每行一个 区域/节点','textarea']],async f=>{
          const nodes=String(f.get('nodes')).trim().split(/\r?\n/).map(line=>{
            const parts=line.trim().split('/');
            if(parts.length!==2) throw new Error('每行须填写区域/节点。');
            return {region:parts[0],node:parts[1]};
          });
          await call(url+'/connector','PUT',{environment_rev:access.environment_rev,enabled:true,nodes}); await trainBoard();
        }));
        if(access.enabled) details.append(actionButton('暂停连接器',async()=>{
          await call(url+'/connector','PUT',{environment_rev:access.environment_rev,enabled:false,nodes:access.nodes}); await trainBoard();
        }));
      }
    }));
  }
  const editors=$('train-editors');
  editors.replaceChildren();
  if (canRegisterTargets()) {
    if (repos.length) editors.append(trainEditor('登记服务',[['code','服务代码','text'],['name','服务名称','text'],['owner','服务负责人账号 ID','number'],
      ['repo','仓库','select',repos.map(r=>[r.id,r.name])]],async f=>{
      await call(base,'POST',{code:f.get('code'),name:f.get('name'),repository_id:Number(f.get('repo')),owner_id:Number(f.get('owner'))});await trainBoard();
    }));
    if (baselines.length && graph.services.length) editors.append(trainEditor('创建列车',[['code','列车代码','text'],['title','标题','text'],
      ['baseline','冻结基线','select',baselines.map(b=>[b.id,b.title])],['stage','预发环境','select',envs.filter(e=>e.stage==='staging').map(e=>[e.id,e.name])],
      ['prod','生产环境','select',envs.filter(e=>e.stage==='production').map(e=>[e.id,e.name])],
      ['services','列车组件','multiple',graph.services.map(s=>[s.service_id,s.name])]],async f=>{
      const train=await call(projectPath('/release-trains'),'POST',{code:f.get('code'),title:f.get('title'),baseline_id:Number(f.get('baseline')),
        staging_id:Number(f.get('stage')),production_id:Number(f.get('prod')),service_ids:f.getAll('services').map(Number)});
      await trainBoard(train.id);
    }));
  }
  $('train-list').replaceChildren(...trains.map(t=>actionButton(t.title+' · '+trainStates[t.state],()=>trainDetail(t.id,byId))));
  $('train-detail').replaceChildren();
  $('train-board').hidden=false;
  await trainCalendar(id => openCalendarDetail(trainId => trainDetail(trainId,byId), id, 'train-detail'));
  if (selected) await trainDetail(selected,byId);
}

async function trainDetail(id,services,selectedWave=null) {
  const path=projectPath('/release-trains/'+id);
  const t=await call(path);
  const detail=$('train-detail');
  detail.replaceChildren(textNode('h3',t.title+' · '+trainStates[t.state]),textNode('p','基线 #'+t.baseline_id+' · 修订 '+t.train_rev));
  const act=async (action,input) => {await call(path+'/'+action,'POST',{revision:t.train_rev,...input}); await trainBoard(id);};
  if (!t.train_rev) {
    if(canRegisterTargets()) detail.append(actionButton('封板并生成清单',()=>act('freeze',{})));
    return;
  }
  const [gates,canary]=await Promise.all([call(path+'/gates'),call(path+'/canary')]);
  detail.append(textNode('p','生产环境 '+gates.production.name+' · 环境修订 '+gates.production.environment_rev));
  const waves=document.createElement('section');
  waves.className='train-wave-board';
  detail.append(waves);
  const download=textNode('a','下载修订 '+t.train_rev+' 的制品清单');
  download.href=path+'/manifests/'+t.train_rev;
  const readiness=document.createElement('section');
  readiness.className='train-readiness';
  readiness.append(textNode('h4','预演与签核'),download);
  detail.append(readiness);
  const firstBlock=gates.components.find(c=>!c.ready);
  if (firstBlock) {
    const reason=firstBlock.targets.some(target=>target.state==='failed') ? '预演失败'
      : !firstBlock.passed ? '预演待通过' : !gates.production.enabled ? '生产连接器待授权' : '待运维签核';
    const link=textNode('a',`${services.get(firstBlock.service_id)?.name ?? firstBlock.code} · ${reason}`);
    link.href='#train-service-'+firstBlock.service_id;
    const summary=textNode('p','首个阻断项 ');
    summary.className='train-blocker';
    summary.append(link);
    readiness.append(summary);
  }
  for(const c of gates.components) {
    const card=document.createElement('article');
    card.id='train-service-'+c.service_id;
    card.tabIndex=-1;
    card.append(textNode('h5',services.get(c.service_id)?.name ?? c.code),trainDigest('冻结制品',c.digest));
    const required=document.createElement('section');
    required.className='train-required';
    required.setAttribute('aria-label','必签预演证据');
    required.append(textNode('h6','必签预演证据'),textNode('p',`${gates.staging.name} · 环境修订 ${gates.staging.environment_rev}`));
    if (!gates.staging.enabled) required.append(textNode('p','预演连接器待授权'));
    if (!gates.staging.nodes.length) required.append(textNode('p','缺少预演节点配置'));
    for(const n of gates.staging.nodes) {
      const check=c.targets.find(x=>x.target===n.node);
      const target=document.createElement('div');
      target.className='train-required-target';
      target.append(textNode('p',n.region+'/'+n.node+' · '+({passed:'探针通过',failed:'探针失败',pending:'等待回执'}[check?.state] || '待预演')));
      if (check) target.append(textNode('p',`预演 #${check.id} · 清单修订 ${check.revision} · 环境修订 ${check.staging_rev}`));
      if(check?.receipt) {
        const receipt=document.createElement('details');
        receipt.open=check.state==='failed';
        receipt.append(textNode('summary','查看探针回执'),textNode('code',JSON.stringify(check.receipt.probe)));
        if (check.receipt.observed_digest && check.receipt.observed_digest !== c.digest) {
          receipt.append(trainDigest('节点读取到的制品',check.receipt.observed_digest));
        }
        target.append(receipt);
      }
      if(t.state==='frozen' && gates.staging.enabled && gates.staging.owner_id===state.actor.account_id && !['passed','failed'].includes(check?.state))
        target.append(actionButton('预演 '+c.code+' / '+n.node,()=>act('rehearse',{service_id:c.service_id,node:n.node})));
      required.append(target);
    }
    const signoff=document.createElement('section');
    signoff.className='train-required';
    signoff.setAttribute('aria-label','生产环境签核');
    signoff.append(textNode('h6','生产环境签核'),textNode('p',`${gates.production.name} · 环境修订 ${gates.production.environment_rev}`));
    if (c.approval) {
      const a=c.approval;
      signoff.append(textNode('p',`签核 #${a.id} · 签核人 #${a.approved_by} · 有效至 ${trainTime(a.expires_at)}`),
        textNode('p',`签核时清单修订 ${a.signed_revision} · 制品修订 ${a.pin_revision} · 预演环境修订 ${a.staging_rev} · 生产环境修订 ${a.production_rev}`));
    } else signoff.append(textNode('p', !c.passed ? '缺少通过的必签预演' : !gates.production.enabled ? '生产连接器待授权' : '待运维签核'));
    if (c.passed && t.state==='frozen' && gates.production.owner_id===state.actor.account_id) signoff.append(trainEditor('签核 '+c.code,
      [['expires','签核有效至（UTC）','datetime-local']],f=>act('approve',{service_id:c.service_id,digest:c.digest,
        staging_rev:gates.staging.environment_rev,production_rev:gates.production.environment_rev,expires_at:f.get('expires')+':00Z'})));
    card.append(required,signoff);
    const latest=services.get(c.service_id);
    if(canRegisterTargets() && ['frozen','scheduled'].includes(t.state) && latest?.digest && latest.digest!==c.digest)
      card.append(trainEditor('替换 '+c.code,[['reason','变更原因','text']],f=>act('replace',{service_id:c.service_id,digest:latest.digest,reason:f.get('reason')})));
    readiness.append(card);
  }
  if (gates.ready && canRegisterTargets() && t.state==='frozen') {
    const conflict = document.createElement('div');
    conflict.setAttribute('role','alert');
    const editor = trainEditor('预约生产窗口',
      [['start','开始（UTC）','datetime-local'],['end','结束（UTC）','datetime-local']], async f => {
        conflict.replaceChildren();
        try {
          await act('window',{starts_at:f.get('start')+':00Z',ends_at:f.get('end')+':00Z'});
        } catch (error) {
          const existing = error.details;
          if (!existing?.window_id || !existing.starts_at || !existing.environment_name) throw error;
          const alert = document.createElement('article');
          alert.className = 'calendar-conflict';
          alert.append(textNode('h4',`${existing.environment_name} · 预约冲突`),
            textNode('p',`窗口 #${existing.window_id} · 列车 #${existing.train_id}`),
            textNode('p',`${trainTime(existing.starts_at)} 至 ${trainTime(existing.ends_at)}`));
          conflict.append(alert);
        }
      });
    editor.querySelector('form').append(conflict);
    readiness.append(editor);
  }
  trainCanaryBoard(waves,path,t,gates,services,canary,()=>trainDetail(id,services));
  if (!canary.plan) await trainWaveBoard(waves,path,t,gates,services,selectedWave,wave=>trainDetail(id,services,wave));
}

async function trainServiceConnection(path, card, service) {
  const current = await call(path);
  const config = current.connection;
  const panel = document.createElement('section');
  panel.className = 'train-service-connection';
  panel.append(textNode('h5','服务连接'),textNode('p',
    `部署连接 ${current.deploy==='configured'?'已配置':'未配置'} · 指标连接 ${current.metrics==='configured'?'已配置':'未配置'}`));
  if (config) panel.append(textNode('p',`修订 ${config.revision} · CI ${config.ci_source} · 部署 ${config.deployment_key} · 指标 ${config.metric_key}`),
    textNode('p','必过检查 '+config.required_checks.join('、')));
  if (service.owner_id===state.actor.account_id) {
    const fields=[['ci_source','CI 来源','text'],['deployment_key','部署标识','text'],['metric_key','指标标识','text'],
      ['required_checks','必过检查（每行一个）','textarea']];
    const editor=trainEditor('保存服务连接',fields,async data=>{
      const values=Object.fromEntries(data);
      values.required_checks=values.required_checks.split(/\r?\n/).map(s=>s.trim()).filter(Boolean);
      await call(path,'PUT',{revision:config?.revision ?? 0,...values});
      await trainServiceConnection(path,card,service);
    });
    if (config) for (const [name] of fields) editor.querySelector('[name='+name+']').value=
      Array.isArray(config[name]) ? config[name].join('\n') : config[name];
    panel.append(editor);
  }
  const previous=card.querySelector('.train-service-connection');
  if (previous) previous.replaceWith(panel);
  else card.append(panel);
}

function trainCanaryBoard(root,path,train,gates,services,data,draw) {
  const {plan,draft,actions,windows,versions}=data;
  const panel=document.createElement('section');
  panel.className='train-canary-board';
  panel.append(textNode('h4','灰度发布与实测门禁'));
  root.append(panel);
  const active=plan ?? draft;
  const owner=gates.production.owner_id===state.actor.account_id;
  const manager=canRegisterTargets();
  const allowed=manager && ['frozen','scheduled'].includes(train.state) && (!plan || plan.state==='approved');
  const act=async (command,input)=>{await call(path+'/canary/'+command,'POST',input);await draw();};
  const key=p=>({policy_revision:p.policy_revision,policy_digest:p.policy_digest});
  if (allowed) {
    const fields=[['traffic','流量阶梯（百分比，逗号分隔）','text'],['window_seconds','窗口秒数','number'],
      ['max_delay_seconds','指标最晚到达秒数','number'],['min_requests','每窗口最少候选请求','number'],
      ['max_error_bps','候选错误率上限（基点）','number'],['consecutive_windows','连续窗口数','number'],
      ['automatic_restore','超标后恢复方式','select',[[1,'自动恢复'],[0,'由环境负责人恢复']]]];
    const editor=trainEditor('预览灰度策略',fields,data=>{
      const terms=Object.fromEntries(fields.slice(1,-1).map(([name])=>[name,Number(data.get(name))]));
      return act('preview',{...terms,revision:train.train_rev,previous_policy_revision:versions[0]?.policy_revision ?? 0,
        traffic_waves:data.get('traffic').split(',').map(n=>Math.round(Number(n)*100)),automatic_restore:data.get('automatic_restore')==='1'});
    });
    for (const [name,value] of Object.entries({traffic:'10,100',window_seconds:60,max_delay_seconds:180,min_requests:100,
      max_error_bps:200,consecutive_windows:2})) editor.querySelector('[name='+name+']').value=value;
    editor.querySelector('[name=max_error_bps]').min='0';
    panel.append(editor);
  }
  if (!active) return;
  const names={draft:'待签核',approved:'已签核',running:'观测中',recovering:'恢复核对中',recovered:'已核实恢复',
    blocked:'已阻断',completed:'已通过'};
  const reasons={deployment_pending:'等待实际部署回读',healthy_windows:'连续有效窗口达标',error_threshold_exceeded:'连续窗口超过错误率上限',
    waiting_for_windows:'等候有效指标',candidate_sample_too_low:'候选样本不足',metrics_arrived_late:'指标已过时',
    metric_identity_mismatch:'指标与部署范围不匹配',deployment_readback_changed:'实际部署已变化',metric_source_unavailable:'指标连接不可用',
    observing_consecutive_windows:'等候连续窗口',metric_window_gap:'观测窗口不连续'};
  const serviceName=id=>services.get(id)?.name ?? '服务 #'+id;
  for (const entry of [plan,draft].filter(Boolean)) {
    const terms=entry.policy;
    const summary=document.createElement('article');
    summary.dataset.canaryState=entry.state;
    summary.append(textNode('h5',`策略 ${entry.policy_revision} · ${names[entry.state] ?? entry.state}`),
      trainDigest('策略 SHA-256',entry.policy_digest),
      textNode('p',`流量 ${terms.traffic_waves.map(x=>x/100+'%').join(' → ')} · 每 ${terms.window_seconds} 秒至少 ${terms.min_requests} 次候选请求 · ${terms.consecutive_windows} 个连续窗口 · 错误率上限 ${terms.max_error_bps/100}%`),
      textNode('p',`环境修订 ${entry.production_rev} · 逾期上限 ${terms.max_delay_seconds} 秒 · ${terms.automatic_restore?'超标自动恢复':'环境负责人发起恢复'}`));
    if (entry.current_wave) summary.append(textNode('p',`波次 ${entry.current_wave} · ${reasons[entry.reason] ?? entry.reason ?? names[entry.state]}`));
    for (const component of terms.components) summary.append(textNode('h6',serviceName(component.service_id)),
      textNode('p',`CI ${component.build.source} · ${component.build.provider_repository_id} · ${component.build.provider_run_id}`),
      trainDigest('构建提交',component.build.commit_sha),trainDigest('候选 B',component.build.digest),trainDigest('稳定 A',component.healthy_digest));
    if (entry.state==='draft' && owner) summary.append(actionButton('签核此灰度策略',()=>act('approve',key(entry))));
    if (entry.state==='approved' && manager && train.state==='scheduled')
      summary.append(actionButton('开始灰度波次 1',()=>act('advance',{...key(entry),wave:1})));
    if (entry.state==='running' && (manager || owner))
      summary.append(actionButton('读取实测指标',()=>act('refresh',key(entry))));
    if (entry.state==='running' && entry.gate==='allowed' && manager && entry.current_wave < terms.traffic_waves.length)
      summary.append(actionButton('推进灰度波次 '+(entry.current_wave+1),()=>act('advance',{...key(entry),wave:entry.current_wave+1})));
    if (entry.state==='blocked' && entry.reason==='error_threshold_exceeded' && owner)
      summary.append(actionButton('恢复稳定版本 A',()=>act('recover',key(entry))));
    panel.append(summary);
  }
  if (actions.length) {
    const evidence=document.createElement('details');
    evidence.open=true;
    evidence.append(textNode('summary','实际部署回读'));
    for (const action of actions) {
      const actual=action.receipt?.observed;
      evidence.append(textNode('p',`${serviceName(action.service_id)} · 波次 ${action.wave} · ${action.kind==='restore'?'恢复':'部署'} · ${actual?`B ${actual.traffic_bps/100}% / A ${(10000-actual.traffic_bps)/100}%，副本 ${actual.candidate_replicas}/${actual.baseline_replicas}`:action.state}`),
        trainDigest('操作键',action.operation_key));
      if (actual) evidence.append(textNode('p',`部署 ${actual.deployment_id} · 回读 ${trainTime(action.verified_at)}`));
    }
    panel.append(evidence);
  }
  if (windows.length) {
    const metrics=document.createElement('details');
    metrics.append(textNode('summary',`有效指标窗口（${windows.length}）`));
    for (const window of windows) {
      const {candidate,baseline,source,replicas}=window.samples;
      metrics.append(textNode('h6',`${serviceName(window.service_id)} · 波次 ${window.wave}`),
        textNode('p',`${trainTime(window.window_start)} 至 ${trainTime(window.window_end)} · 部署 ${source.deployment_id}`),
        textNode('p',`B ${candidate.requests} 次请求 / ${candidate.errors} 次错误${candidate.rate_bps===null?'':`（${candidate.rate_bps/100}%）`} · A ${baseline.requests} 次请求 / ${baseline.errors} 次错误${baseline.rate_bps===null?'':`（${baseline.rate_bps/100}%）`} · 副本 ${replicas.candidate}/${replicas.baseline}`),
        trainDigest('指标回执',window.receipt_digest));
    }
    panel.append(metrics);
  }
}

function trainObservation(observation,plan) {
  const panel=document.createElement('details');
  const decisions={allow:'可推进',pause:'超出错误率上限',await_samples:'样本不足'};
  panel.className='train-observation';
  panel.dataset.decision=observation.decision;
  panel.append(textNode('summary','观测 #'+observation.observation_id+' · '+decisions[observation.decision]));
  panel.append(textNode('p',`每侧最少 ${plan.min_requests} 次请求 · 错误率上限 ${plan.max_error_bps/100}%`),
    textNode('p',observation.last_measured_at ? '最后样本 '+trainTime(observation.last_measured_at) : '观测窗口内暂无样本'),
    textNode('p','本次判定计算至 '+trainTime(observation.sample_through)));
  const windows=document.createElement('div');
  windows.className='train-observation-windows';
  for (const [label,from,to,samples,requests,errors] of [
    ['变更前',observation.before_from,observation.anchor_at,observation.before_sample_count,observation.before_requests,observation.before_errors],
    ['变更后',observation.anchor_at,observation.after_until,observation.after_sample_count,observation.after_requests,observation.after_errors]
  ]) {
    const segment=document.createElement('section');
    segment.className='train-observation-window';
    segment.dataset.empty=String(samples===0);
    segment.append(textNode('strong',label),textNode('p',`${trainTime(from)} 至 ${trainTime(to)}`));
    if (samples===0) segment.append(textNode('p','缺少样本'));
    else {
      const volume=document.createElement('meter');
      volume.max=plan.min_requests;
      volume.value=Math.min(requests,plan.min_requests);
      volume.setAttribute('aria-label',label+'最低请求量进度');
      segment.append(volume,textNode('p',`${samples} 个样本 · ${requests} 次请求 · ${errors} 次错误`));
    }
    windows.append(segment);
  }
  panel.append(windows);
  if (observation.waiver_id) panel.append(textNode('p','豁免 #'+observation.waiver_id+' · 有效至 '+trainTime(observation.expires_at)));
  return panel;
}

async function trainWaveBoard(detail,path,t,gates,services,currentWave,refresh) {
  const board=await call(path+'/wave-plan');
  const owner=gates.production.owner_id===state.actor.account_id;
  const manager=canRegisterTargets();
  let selected=board.waves.some(wave=>wave.wave_id===currentWave) ? currentWave
    : (board.waves.find(wave=>!['done','recovered'].includes(wave.state)) ?? board.waves.at(-1))?.wave_id;
  const post=async (url,body,headers)=>{await call(url,'POST',body,headers);await refresh(selected);};
  const waveList=document.createElement('div');
  waveList.className='train-waves';
  const wavePicker=document.createElement('div');
  wavePicker.className='train-wave-picker';
  wavePicker.setAttribute('role','group');
  wavePicker.setAttribute('aria-label','选择生产波次');
  detail.append(textNode('h4','生产波次'));
  if (board.window) detail.append(textNode('p',`生产窗口 #${board.window.window_id} · ${trainTime(board.window.starts_at)} 至 ${trainTime(board.window.ends_at)}`));
  detail.append(wavePicker,waveList);
  const serviceName=id=>services.get(id)?.name ?? '服务 #'+id;
  const plan=board.plan;
  if ((!plan || plan.production_rev!==board.environment_rev) && manager && ['frozen','scheduled'].includes(t.state)) {
    detail.append(trainEditor('编排生产波次',[['waves','每行填写百分比和区域，如 10 cn eu','textarea'],
      ['minimum','每个观测窗口最少请求数','number'],['threshold','错误率上限（万分之一）','number'],['interval','前后观测各取多少秒','number']],f=>{
        const waves=f.get('waves').trim().split(/\r?\n/).map(line=>{
          const [percent,...regions]=line.trim().split(/\s+/);
          return {percent:Number(percent),regions};
        });
        return post(path+'/wave-plan',{revision:t.train_rev,waves,min_requests:Number(f.get('minimum')),
          max_error_bps:Number(f.get('threshold')),interval_seconds:Number(f.get('interval'))});
      }));
  }
  const recovery=['paused','recovered'].includes(t.state) ? await call(path+'/recovery') : null;
  const failure=board.waves.some(w=>w.state==='failed');
  if((owner || manager) && !recovery?.recovery && !failure && ['scheduled','running','paused'].includes(t.state)) {
    const paused=t.state==='paused';
    detail.append(trainEditor(paused?'继续原定波次':'暂停发布',[['reason','操作原因','text']],
      f=>post(path+'/'+(paused?'resume':'pause'),{reason:f.get('reason')})));
  }
  if(recovery) {
    const recPath=path+'/recovery';
    if(!recovery.recovery && owner) detail.append(trainEditor('准备恢复已变更节点',[['reason','恢复原因','text']],
      f=>post(recPath,{revision:t.train_rev,reason:f.get('reason')})));
    if(recovery.recovery) {
      const rec=recovery.recovery;
      const names={inspecting:'兼容性核验中',ready:'兼容性核验通过',restoring:'恢复中',repair:'需要前向修复',done:'恢复完成'};
      detail.append(textNode('h4','恢复 #'+rec.recovery_id+' · '+names[rec.state]),textNode('p',rec.reason));
      for(const item of recovery.items) {
        const target=document.createElement('article');
        target.append(textNode('h5',item.node+' / '+serviceName(item.service_id)),trainDigest('本次部署版本',item.digest),
          trainDigest('恢复目标',item.previous_digest));
        if (item.inspection) target.append(trainDigest('兼容性检查时在线版本',item.inspection.actual_digest));
        if (item.verified_at) target.append(trainDigest('实际恢复回读',item.receipt.verified_digest),textNode('p',trainTime(item.verified_at)));
        else target.append(textNode('p','待恢复'));
        detail.append(target);
      }
      if(recovery.repair) detail.append(textNode('p','前向修复单 #'+recovery.repair.id),textNode('code',JSON.stringify(recovery.repair.evidence)));
      if(owner && ['inspecting','ready','restoring'].includes(rec.state)) {
        const inspect=rec.state==='inspecting';
        const next=recovery.items.find(x=>inspect?!x.inspection:!x.verified_at);
        if(next) detail.append(actionButton((inspect?'检查旧版本兼容性 · ':'恢复并回读 · ')+next.node,
          ()=>post(recPath+'/step',{revision:t.train_rev,item_id:next.id,phase:inspect?'inspect':'restore'})));
      }
    }
  }
  if(!plan) {
    waveList.append(textNode('p','尚未编排生产波次。'));
    return;
  }
  for(const wave of board.waves) {
    const card=document.createElement('details');
    card.className='train-wave';
    card.name='production-waves';
    card.open=wave.wave_id===selected;
    card.dataset.state=wave.state;
    card.id='train-wave-'+wave.wave_id;
    const wavePath=path+'/waves/'+wave.wave_id;
    const waveTitle='第 '+wave.sequence_no+' 波 · '+(waveStates[wave.state] ?? wave.state);
    const title=textNode('summary',waveTitle);
    const select=textNode('button',waveTitle);
    select.type='button';
    select.dataset.waveId=String(wave.wave_id);
    select.setAttribute('aria-pressed',String(card.open));
    select.setAttribute('aria-controls',card.id);
    select.addEventListener('click',()=> { card.open=true; });
    card.addEventListener('toggle',()=>{
      if (!card.open || !card.isConnected) return;
      selected=wave.wave_id;
      for (const button of wavePicker.children) button.setAttribute('aria-pressed',String(button.dataset.waveId===String(selected)));
    });
    wavePicker.append(select);
    card.append(title,textNode('p','固定目标 '+wave.targets.join('、')));
    if (wave.progress) {
      const {completed,total,unknown,first_pending:pending}=wave.progress;
      card.append(textNode('p',`已回读 ${completed} / ${total} 项${unknown ? ` · ${unknown} 项结果未知` : ''}`));
      if (pending) card.append(textNode('p',`${serviceName(pending.service_id)} / ${pending.node} · ${targetStates[pending.state] ?? pending.state}`));
    }
    const obs=wave.observation;
    if (obs) card.append(trainObservation(obs,plan));
    else card.append(textNode('p','待生成观测判定'));
    if(wave.execution_id) {
      card.append(actionButton(wave.progress?.unknown ? '查询未知结果与节点回执' : '查看节点回执与调用时间线',async()=>{
        const execution=await call(path+'/executions/'+wave.execution_id);
        let report=card.querySelector('.wave-trace');
        if(!report) {report=document.createElement('section');report.className='wave-trace';card.append(report);}
        report.replaceChildren(textNode('p','执行 #'+execution.execution_id+' · Trace '+execution.trace_id));
        for(const node of execution.targets) {
          report.append(textNode('p',node.node+' / '+serviceName(node.service_id)+' · '+(targetStates[node.state] ?? node.state)),
            trainDigest('目标制品',node.digest));
          if (node.receipt && Object.hasOwn(node.receipt,'observed_digest')) report.append(trainDigest('实际回读',node.receipt.observed_digest));
          else report.append(textNode('p','待回读'));
          if(owner && ['unknown','done','failed'].includes(node.state)) report.append(trainEditor('登记 '+node.node+' 手工接管回执',
            [['reference','外部工单或回执编号','text']],f=>post(path+'/executions/'+wave.execution_id+'/handover',
              {operation:node.operation_key,node:node.node,digest:node.digest,external_receipt:f.get('reference')})));
        }
        for(const handover of execution.handovers) report.append(textNode('p','外部回执 '+handover.details.external_receipt+' · '+handover.details.node));
        for(const event of execution.timeline) report.append(textNode('p',event.started_at+' UTC · '+event.node+' · '+event.command+' · '+event.outcome));
      }));
    } else if (['scheduled','running','paused'].includes(t.state) && (canTest() || manager)) {
      card.append(trainEditor('录入监控样本',[['key','采样编号','text'],['measured','测量时间（UTC）','datetime-local'],
        ['requests','请求数','number'],['errors','错误数','number']],f=>post(wavePath+'/samples',{sample_key:f.get('key'),
          measured_at:f.get('measured').padEnd(19,':00')+'Z',requests:Number(f.get('requests')),errors:Number(f.get('errors'))})),
        actionButton('计算观测窗口',()=>post(wavePath+'/observations',{})));
      if(obs?.decision==='pause' && owner && !obs.waiver_id) card.append(trainEditor('登记限时豁免',[['reason','豁免依据','text'],
        ['expiry','到期时间（UTC）','datetime-local']],f=>post(wavePath+'/waivers',{observation_id:obs.observation_id,reason:f.get('reason'),expires_at:f.get('expiry')+':00Z'})));
      if(manager && board.window && (obs?.decision==='allow' || obs?.waiver_id) && t.state!=='paused') {
        const key=['wave',t.id,wave.wave_id,t.train_rev,obs.observation_id,board.window.approval_id].join('-');
        card.append(actionButton('推进第 '+wave.sequence_no+' 波',()=>post(wavePath+'/advance',{revision:t.train_rev,approval_id:board.window.approval_id,
          observation_id:obs.observation_id},{'Idempotency-Key':key})));
      }
    }
    waveList.append(card);
  }
}

$('open-trains').addEventListener('click',()=>run(()=>trainBoard()));
