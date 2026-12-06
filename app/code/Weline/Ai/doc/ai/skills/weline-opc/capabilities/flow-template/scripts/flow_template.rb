#!/usr/bin/env ruby
# frozen_string_literal: true
# flow_template.rb — 系统流程模板引擎（list / show / recommend / validate / instantiate）
#
# 只读系统模板 + 写项目流程声明（不跑工作流、不改 automation）。
# 依赖：Ruby stdlib yaml（无第三方 gem）。
#
# 用法:
#   flow_template.rb list
#   flow_template.rb show <tpl_id>
#   flow_template.rb recommend --site <domain>
#   flow_template.rb validate <path.tpl.yaml>
#   flow_template.rb instantiate --tpl <id> --site <domain> [--org <org>] [--dry-run] [--force]

require 'yaml'
require 'json'
require 'date'
require 'time'
require 'fileutils'
require 'optparse'

SKILL_ROOT = File.expand_path('../../../', __dir__)              # …/weline-opc
TPL_DIR    = File.join(SKILL_ROOT, 'references', 'flow-templates')
REGISTRY   = File.join(ENV['HOME'], '.weline-ops', 'registry.json')
SITES_ROOT = File.join(ENV['HOME'], '.weline-ops', 'sites')
ORGS_ROOT  = File.join(ENV['HOME'], '.weline-ops', 'orgs')

def die(msg)
  warn "[flow_template] ERROR: #{msg}"
  exit 2
end

def info(msg)
  puts "[flow_template] #{msg}"
end

def tpl_files
  Dir.glob(File.join(TPL_DIR, '*.tpl.yaml')).sort
end

def tpl_id_of(path)
  File.basename(path, '.tpl.yaml')
end

def load_tpl(id)
  f = File.join(TPL_DIR, "#{id}.tpl.yaml")
  die("template not found: #{id} (have: #{tpl_files.map { |p| tpl_id_of(p) }.reject { |x| x.start_with?('_') }.join(', ')})") unless File.exist?(f)
  YAML.load_file(f)
rescue Psych::SyntaxError => e
  die("template #{id} YAML invalid: #{e.message}")
end

def all_tpls
  tpl_files.reject { |p| File.basename(p).start_with?('_') }.map do |p|
    { id: tpl_id_of(p), data: (YAML.load_file(p) rescue nil), path: p }
  end.reject { |t| t[:data].nil? }
end

# ---------- validate ----------
REQUIRED = %w[tpl_schema tpl_id title layer inherits owner_org version workflows].freeze
LAYERS   = %w[system org project].freeze
APPLIES_KEYS = %w[business_type money_model has_authorization requires_data intent].freeze

def validate_template(path)
  errors = []
  warns  = []
  data = (YAML.load_file(path) rescue (return ["YAML parse failed: #{$!.message}"]))
  REQUIRED.each { |k| errors << "missing required field: #{k}" unless data.key?(k) }
  errors << "layer must be one of #{LAYERS}" unless LAYERS.include?(data['layer'])
  # workflows[].path resolves
  Array(data['workflows']).each_with_index do |w, i|
    p = w['path']
    if p.nil? || p.to_s.empty?
      errors << "workflows[#{i}].path empty"
    else
      abs = File.expand_path(p, SKILL_ROOT)
      errors << "workflows[#{i}].path not found: #{p}" unless File.exist?(abs)
    end
  end
  # params have type
  (data['params'] || {}).each do |k, v|
    errors << "param #{k} missing type" unless v.is_a?(Hash) && v['type']
    if v.is_a?(Hash) && v['type'] == 'enum' && !(v['values'].is_a?(Array) && !v['values'].empty?)
      errors << "enum param #{k} needs non-empty values"
    end
  end
  # applies_when keys
  (data['applies_when'] || {}).each_key do |k|
    warns << "applies_when unknown key: #{k}" unless APPLIES_KEYS.include?(k)
  end
  # inherits chain (no cycle, base rules)
  inh = data['inherits']
  if data['layer'] == 'system' && !inh.nil? && inh != 'system/_base'
    warns << "system layer should inherit null or system/_base (got #{inh})"
  end
  { errors: errors, warns: warns, data: data }
end

# ---------- recommend ----------
def read_json(path)
  return nil unless File.exist?(path)
  JSON.parse(File.read(path))
rescue JSON::ParserError
  nil
end

def site_ctx(domain)
  ctx = { registry: nil, money_model: nil, persona: nil, gaps: false, existing_flows: [] }
  reg = read_json(REGISTRY)
  ctx[:registry] = reg.dig('sites', domain) if reg
  mm_file = File.join(SITES_ROOT, domain, 'money-model.yaml')
  ctx[:money_model] = (YAML.load_file(mm_file) rescue nil) if File.exist?(mm_file)
  local_path = ctx.dig(:registry, 'local_path') || ctx.dig(:registry, 'ledger_path')
  # persona may live in registry local_path/opc/site-persona.md
  cand = []
  cand << File.join(local_path.sub('~', ENV['HOME']), 'opc', 'site-persona.md') if local_path
  cand << File.join(SITES_ROOT, domain, 'marketing', 'inputs', 'persona-ref.md')
  ctx[:persona] = cand.find { |f| File.exist?(f) }
  ctx[:gaps] = File.exist?(File.join(SITES_ROOT, domain, 'marketing', 'inputs', 'gaps.md'))
  flows_dir = File.join(SITES_ROOT, domain, 'flows')
  ctx[:existing_flows] = Dir.glob(File.join(flows_dir, '*.yaml')).map { |f| File.basename(f, '.yaml') } if Dir.exist?(flows_dir)
  ctx
end

def score_template(tpl, ctx, intent)
  aw = tpl['applies_when'] || {}
  score = 50
  reasons = []
  btype = ctx.dig(:registry, 'business_type')
  if btype && Array(aw['business_type']).include?(btype)
    score += 20; reasons << "business_type=#{btype} 命中"
  end
  mmod = ctx.dig(:money_model, 'model_id')
  if mmod && (Array(aw['money_model']).empty? || Array(aw['money_model']).include?(mmod))
    score += 20; reasons << "money_model=#{mmod} 匹配"
  elsif mmod && Array(aw['money_model']).any? && !Array(aw['money_model']).include?(mmod)
    score -= 5; reasons << "money_model=#{mmod} 不在模板候选"
  end
  hits = Array(aw['intent']).count { |kw| intent && intent.include?(kw.to_s) }
  if hits.positive?
    inc = [25 + (hits - 1) * 3, 30].min
    score += inc; reasons << "意图命中 #{hits} 词"
  end
  # data/gaps penalty: template requires_data vs known gaps/persona channel state
  req_data = Array(aw['requires_data'])
  gaps_n = req_data.size # best-effort: assume required data may be missing unless persona shows ready
  if req_data.any? && ctx[:persona].nil?
    score -= 10 * req_data.size; reasons << "缺数据源(无 persona 状态) -#{10 * req_data.size}"
  elsif req_data.any?
    score += 15; reasons << "requires_data 有 persona 佐证"
  end
  score -= 40 if ctx[:existing_flows].include?(tpl['tpl_id'])
  reasons << "已有同类流程，降权" if ctx[:existing_flows].include?(tpl['tpl_id'])
  fit = 'ready'
  fit = 'needs_data' if req_data.any? && ctx[:persona].nil?
  fit = 'exists' if ctx[:existing_flows].include?(tpl['tpl_id'])
  { id: tpl['tpl_id'], title: tpl['title'], score: [[score, 0].max, 100].min,
    why: reasons.join('；'), gaps: Array(tpl['requires_gaps']), fit: fit }
end

def cmd_recommend(domain, intent)
  die('--site required') if domain.nil? || domain.empty?
  ctx = site_ctx(domain)
  res = all_tpls.map { |t| score_template(t[:data], ctx, intent) }
                  .reject { |r| r[:id] == '_base' }
                  .sort_by { |r| -r[:score] }.first(3)
  res.each_with_index { |r, i| r[:rank] = i + 1; r[:badge] = i.zero? ? '推荐' : '备选' }
  out = {
    site: domain,
    intent: intent,
    context_used: ctx.compact.keys,
    recommendations: res,
    fallback_if_none: '从零（_base.tpl.yaml 手写 org/project 模板）',
    next: '用户选一个 → flow_template.rb instantiate --tpl <id> --site <domain>'
  }
  puts out.to_yaml
end

# ---------- instantiate (merge chain) ----------
def deep_merge(a, b)
  return b unless a.is_a?(Hash) && b.is_a?(Hash)
  (a.keys | b.keys).each_with_object({}) do |k, h|
    h[k] = if a.key?(k) && b.key?(k)
             deep_merge(a[k], b[k])
           else
             a.key?(k) ? a[k] : b[k]
           end
  end
end

def merge_list(key, parent, child)
  # merge by id/path
  p = Array(parent).dup
  c = Array(child)
  c.each do |item|
    keyv = item['id'] || item['path']
    idx = p.index { |x| (x['id'] || x['path']) == keyv }
    if item.key?('remove')
      p.reject! { |x| Array(item['remove']).include?(x['id']) }
      next
    end
    if idx
      p[idx] = deep_merge(p[idx], item)
    else
      p << item
    end
  end
  p
end

def load_chain(tpl_id, org)
  base = load_tpl('_base')
  sys = load_tpl(tpl_id)
  chain = [base, sys]
  if org && !org.empty?
    orgf = File.join(ORGS_ROOT, org, 'flow-templates', "#{tpl_id}.yaml")
    chain << (YAML.load_file(orgf) rescue die("org template not found/invalid: #{orgf}"))
  end
  chain
end

def merge_chain(chain)
  merged = {}
  chain.each do |lvl|
    merged = deep_merge(merged, lvl.reject { |k, _| %w[workflows roles produces].include?(k) })
    %w[workflows roles produces].each do |k|
      merged[k] = merge_list(k, merged[k] || [], lvl[k] || []) if lvl.key?(k)
    end
    if lvl['applies_when']
      merged['applies_when'] = deep_merge(merged['applies_when'] || {}, lvl['applies_when'])
    end
    merged['requires_gaps'] = (Array(merged['requires_gaps']) | Array(lvl['requires_gaps']))
  end
  merged
end

def cmd_instantiate(opts)
  id = opts[:tpl] || die('--tpl required')
  domain = opts[:site] || die('--site required')
  chain = load_chain(id, opts[:org])
  merged = merge_chain(chain)
  out_dir = File.join(SITES_ROOT, domain, 'flows')
  out_yaml = File.join(out_dir, "#{id}.yaml")
  out_md   = File.join(out_dir, "#{id}.README.md")

  if File.exist?(out_yaml) && !opts[:force]
    die("项目流程已存在: #{out_yaml}（用 --force 覆盖，会备份旧文件）")
  end

  inh = opts[:org] && !opts[:org].empty? ? "org/#{opts[:org]}/#{id}" : "system/#{id}"
  payload = {
    'layer' => 'project',
    'inherits' => inh,
    'project' => domain,
    'instantiated_at' => Time.now.iso8601,
    'instantiated_by' => "flow-template/1.0.0",
    'merged' => merged
  }
  yaml_body = <<~HDR + payload.to_yaml
    # 由 flow-template 物化生成：#{id} @ #{Time.now.iso8601}
    # 继承链: _base → system/#{id}#{opts[:org] && !opts[:org].empty? ? " → org/#{opts[:org]}/#{id}" : ''}
    # 不自动排程；不改工作流权威定义。排程请用户确认后改 automation.yaml。
  HDR

  if opts[:dry_run]
    info("[dry-run] would write #{out_yaml}")
    puts yaml_body
    return
  end

  FileUtils.mkdir_p(out_dir)
  if File.exist?(out_yaml) && opts[:force]
    bak = "#{out_yaml}.bak.#{Time.now.strftime('%Y%m%d%H%M%S')}"
    FileUtils.cp(out_yaml, bak)
    info("backed up old → #{bak}")
  end
  File.write(out_yaml, yaml_body)

  # README (human)
  wfs = Array(merged['workflows']).map { |w| w['id'] }.join(', ')
  gaps = Array(merged['requires_gaps'])
  params = merged['params'] || {}
  readme = +"# 项目流程：#{merged['title'] || id} (#{domain})\n\n"
  readme << "- 模板: `#{id}`（继承链 `#{inh}`）\n"
  readme << "- 物化时间: #{Time.now.iso8601}\n"
  readme << "- 组合工作流: #{wfs}\n"
  readme << "- 运行方式: OPC 选并跑上述工作流（mode=#{params.dig('mode', 'default') || 'simulate'}）；不自动排程\n"
  readme << "\n## 参数现状\n"
  params.each { |k, v| readme << "- `#{k}` = #{v.is_a?(Hash) ? v['default'].inspect : v.inspect}\n" }
  readme << "\n## 落地前要补的缺口（找用户要）\n"
  gaps.empty? ? readme << "- 无\n" : gaps.each { |g| readme << "- [ ] #{g}\n" }
  readme << "\n## 怎么改成自己的（override_points）\n"
  Array(merged['override_points']).each { |o| readme << "- #{o.to_json}\n" }
  readme << "\n> 改白名单外的东西请另建 tpl_id（fork），不要偷改。再次物化需 `--force`。\n"
  File.write(out_md, readme)

  # merge gaps into marketing/inputs/gaps.md if present
  gm = File.join(SITES_ROOT, domain, 'marketing', 'inputs', 'gaps.md')
  if gaps.any? && File.exist?(gm)
    existing = File.read(gm)
    add = gaps.reject { |g| existing.include?(g) }.map { |g| "- [ ] #{g}（来自流程模板 #{id}）" }
    unless add.empty?
      File.open(gm, 'a') { |f| f.puts("\n## 流程模板缺口（#{id} @ #{Date.today}）"); add.each { |l| f.puts l } }
      info("appended #{add.size} gap(s) → #{gm}")
    end
  end

  info("instantiated → #{out_yaml}")
  info("readme      → #{out_md}")
  info("注意：未改 automation 排程；如需定时，请用户确认后写入 automation.yaml。")
end

# ---------- show / list ----------
def cmd_list
  all_tpls.each do |t|
    d = t[:data]
    aw = d['applies_when'] || {}
    puts format('%-22s %s', t[:id], d['title'])
    puts "    business_type: #{Array(aw['business_type']).join(',')} | intent: #{Array(aw['intent']).first(4).join(',')}"
  end
end

def cmd_show(id)
  d = load_tpl(id)
  puts d.to_yaml
end

# ---------- main ----------
cmd = ARGV.shift
opts = {}
case cmd
when 'list' then cmd_list
when 'show' then id = ARGV.shift || die('show <tpl_id>'); cmd_show(id)
when 'validate'
  path = ARGV.shift || die('validate <path.tpl.yaml>')
  r = validate_template(path)
  if r[:errors].any?
    r[:errors].each { |e| warn "  ERROR #{e}" }
    r[:warns].each { |w| warn "  WARN  #{w}" }
    info("INVALID #{path}"); exit 1
  else
    r[:warns].each { |w| warn "  WARN  #{w}" }
    info("OK #{path}")
  end
when 'recommend'
  domain = nil; intent = nil
  OptionParser.new { |o| o.on('--site D') { |v| domain = v }; o.on('--intent S') { |v| intent = v } }.parse!(ARGV)
  intent ||= ARGV.join(' ')
  cmd_recommend(domain, intent)
when 'instantiate'
  OptionParser.new do |o|
    o.on('--tpl ID') { |v| opts[:tpl] = v }
    o.on('--site D') { |v| opts[:site] = v }
    o.on('--org O') { |v| opts[:org] = v }
    o.on('--dry-run') { opts[:dry_run] = true }
    o.on('--force') { opts[:force] = true }
  end.parse!(ARGV)
  cmd_instantiate(opts)
else
  puts 'usage: flow_template.rb {list|show <id>|recommend --site <d> [--intent ..]|validate <path>|instantiate --tpl <id> --site <d> [--org <o>] [--dry-run] [--force]}'
end
