<?php

declare(strict_types=1);

namespace Weline\Inquiry\Service;


use Weline\Framework\Env\WelineEnv;
use Weline\Captcha\Service\LazyCaptchaClientRuntime;
use Weline\Framework\App\State;
use Weline\Framework\Manager\ObjectManager;
use Weline\Framework\Registry\Service\RegistryModulePresence;
use Weline\Framework\View\Data\DataInterface;
use Weline\Framework\View\Template;
use Weline\Inquiry\Api\InquiryRendererInterface;
use Weline\SystemConfig\Api\ConfigReader;

final class InquiryRenderer implements InquiryRendererInterface
{
    private const ADDRESS_SCRIPT_SOURCE = 'Weline_Theme::js/address.js';
    private const ADDRESS_LOADER_SOURCE = 'Weline_Theme::js/address-loader.js';
    private const ADDRESS_ASSET_BUST = '20260907-district-single2';

    public function __construct(private readonly ConfigReader $config) {}

    public function render(string $code, array $options = []): string
    {
        $code = trim($code);
        if ($code === '') {
            return '<!-- inquiry: missing code -->';
        }

        $id = $this->id((string)($options['id'] ?? ''), $code);
        $mode = in_array(($mode = strtolower((string)($options['mode'] ?? 'inline'))), ['inline', 'modal', 'trigger'], true) ? $mode : 'inline';
        $skin = $this->skin((string)($options['skin'] ?? ''));
        $e = static fn(mixed $value): string => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $selector = trim((string)($options['trigger_selector'] ?? ''));
        $classes = 'weline-inquiry weline-inquiry--' . $e($mode);
        if ($skin !== '') {
            $classes .= ' weline-inquiry--' . $e($skin);
        }
        $html = '<section class="' . $classes . '" id="' . $e($id) . '" data-inquiry-code="' . $e($code) . '" data-inquiry-mode="' . $e($mode) . '"' . ($skin !== '' ? ' data-inquiry-skin="' . $e($skin) . '"' : '') . '>';

        if ($mode !== 'inline' && $selector === '') {
            $html .= '<button type="button" class="weline-inquiry__trigger" data-inquiry-open="' . $e($id) . '">' . $e(__('获取报价')) . '</button>';
        }

        // 无障碍（2026-10-29）：role=dialog 必须有可访问名称，否则 Lighthouse a11y 判失败
        // （实测 .weline-inquiry__dialog 无 aria-label/labelledby → 无障碍 96 而非 100）。
        $dialogLabel = $e(__('咨询表单'));
        $html .= '<div class="weline-inquiry__modal"' . ($mode === 'inline' ? '' : ' hidden') . ' data-inquiry-modal><div class="weline-inquiry__backdrop" data-inquiry-close></div><div class="weline-inquiry__dialog" role="dialog" aria-modal="' . ($mode === 'inline' ? 'false' : 'true') . '" aria-label="' . $dialogLabel . '"><button type="button" class="weline-inquiry__close" data-inquiry-close aria-label="' . $e(__('关闭')) . '">×</button><div class="weline-inquiry__body" data-inquiry-body aria-live="polite"></div></div></div>';
        $html .= $this->baseCss() . $this->css((string)($options['custom_css'] ?? '')) . $this->script($id, $code, $selector, (string)($options['custom_js'] ?? ''), $mode, $skin) . '</section>';

        return $html;
    }

    private function websiteId(): int
    {
        try {
            if (class_exists(\Weline\Websites\Data\WebsiteData::class)) {
                $websiteId = \Weline\Websites\Data\WebsiteData::getWebsiteId();
                if ($websiteId !== null) {
                    return max(0, (int)$websiteId);
                }
            }
        } catch (\Throwable $e) {
            w_log_warning('Inquiry renderer website resolve failed: ' . $e->getMessage(), [], 'inquiry');
        }

        try {
            return max(0, \Weline\Framework\Runtime\RequestContext::getWelineWebsiteId());
        } catch (\Throwable $e) {
            w_log_warning('Inquiry renderer request website resolve failed: ' . $e->getMessage(), [], 'inquiry');
            return 0;
        }
    }

    private function skin(string $input): string
    {
        $input = strtolower(trim($input));
        return in_array($input, ['supplier'], true) ? $input : '';
    }

    private function id(string $input, string $code): string
    {
        $input = preg_replace('/[^A-Za-z0-9_-]/', '-', $input) ?: '';
        return $input !== '' ? substr($input, 0, 96) : 'inquiry-' . substr(hash('sha256', $code . uniqid('', true)), 0, 12);
    }

    private function baseCss(): string
    {
        return '<style data-inquiry-base-style>.weline-inquiry__modal[hidden]{display:none!important}.weline-inquiry__modal{position:fixed;z-index:1000;inset:0;display:grid;place-items:center;padding:var(--weline-space-4,1rem)}.weline-inquiry--inline .weline-inquiry__modal{position:relative;z-index:auto;padding:0;display:block;place-items:normal}.weline-inquiry--inline .weline-inquiry__backdrop{display:none}.weline-inquiry--inline .weline-inquiry__dialog{width:auto;max-height:none;overflow:visible;box-shadow:none}.weline-inquiry--inline .weline-inquiry__close{display:none}.weline-inquiry__backdrop{position:absolute;inset:0;background:var(--weline-theme-overlay,rgba(0,0,0,.72))}.weline-inquiry__dialog{position:relative;z-index:1;width:min(100%,42rem);max-height:calc(100vh - 2rem);overflow:auto;padding:var(--weline-space-6,1.5rem);background:var(--weline-theme-surface-raised,var(--weline-theme-surface,#fff));color:var(--weline-theme-text,#171717);border:var(--weline-theme-border-width,1px) var(--weline-theme-border-style,solid) var(--weline-theme-border,transparent);border-radius:var(--weline-radius-lg,8px);box-shadow:var(--weline-theme-shadow-lg,0 1rem 3rem rgba(0,0,0,.35))}.weline-inquiry__close{position:absolute;top:.75rem;right:.75rem;display:inline-flex;align-items:center;justify-content:center;width:2rem;height:2rem;padding:0;border:var(--weline-theme-border-width,1px) var(--weline-theme-border-style,solid) var(--weline-theme-border,#d5d5d5);border-radius:var(--weline-radius-md,6px);background:var(--weline-theme-surface,#fff);color:var(--weline-theme-text-muted,#666);font-size:1.1rem;line-height:1;cursor:pointer;transition:color var(--weline-motion-fast,.15s) ease,border-color var(--weline-motion-fast,.15s) ease,background var(--weline-motion-fast,.15s) ease}.weline-inquiry__close:hover{color:var(--weline-theme-text,#171717);border-color:var(--weline-theme-primary,#333);background:var(--weline-theme-surface-hover,var(--weline-theme-surface,#fff))}.weline-inquiry__title{margin:0 0 var(--weline-space-4,1rem);font-size:var(--weline-font-size-xl,1.25rem);color:var(--weline-theme-text,#171717)}.weline-inquiry__description{margin:0 0 var(--weline-space-4,1rem);color:var(--weline-theme-text-muted,#666);font-size:var(--weline-font-size-sm,.875rem)}.weline-inquiry__field{display:grid;gap:var(--weline-space-2,.5rem);margin:0 0 var(--weline-space-4,1rem)}.weline-inquiry__field label{color:var(--weline-theme-text,#171717);font-size:var(--weline-font-size-sm,.875rem)}.weline-inquiry__field small{color:var(--weline-theme-text-muted,#888);font-size:var(--weline-font-size-xs,.75rem)}.weline-inquiry__field input:not([type=checkbox]):not([type=radio]),.weline-inquiry__field textarea,.weline-inquiry__field select{width:100%;box-sizing:border-box;padding:.65rem .75rem;border:var(--weline-theme-border-width,1px) var(--weline-theme-border-style,solid) var(--weline-theme-border,#a5a5a5);border-radius:var(--weline-radius-sm,4px);background:var(--weline-theme-surface,#fff);color:var(--weline-theme-text,#171717);font-size:var(--weline-font-size-sm,.875rem);transition:border-color var(--weline-motion-fast,.15s) ease,box-shadow var(--weline-motion-fast,.15s) ease}.weline-inquiry__field input:focus,.weline-inquiry__field textarea:focus,.weline-inquiry__field select:focus{outline:none;border-color:var(--weline-theme-primary,#333);box-shadow:0 0 0 2px var(--weline-theme-primary-surface,rgba(0,0,0,.08))}.weline-inquiry__field input::placeholder,.weline-inquiry__field textarea::placeholder{color:var(--weline-theme-text-subtle,var(--weline-theme-text-muted,#999))}.weline-inquiry__choices{display:flex;flex-wrap:wrap;gap:var(--weline-space-3,.75rem)}.weline-inquiry__choices label{display:inline-flex;align-items:center;gap:var(--weline-space-1,.25rem);color:var(--weline-theme-text,#171717);cursor:pointer}.weline-inquiry__choices input{accent-color:var(--weline-theme-primary,#333)}.weline-inquiry__submit{display:inline-flex;align-items:center;justify-content:center;gap:var(--weline-space-2,.5rem);padding:.7rem 1.5rem;border:none;border-radius:var(--weline-radius-md,6px);background:var(--weline-theme-primary,#333);color:var(--weline-theme-on-primary,#fff);font-size:var(--weline-font-size-sm,.875rem);font-weight:600;cursor:pointer;transition:background var(--weline-motion-fast,.15s) ease,opacity var(--weline-motion-fast,.15s) ease}.weline-inquiry__submit:hover:not(:disabled){background:var(--weline-theme-primary-hover,var(--weline-theme-primary,#333))}.weline-inquiry__submit:disabled{opacity:.6;cursor:not-allowed}.weline-inquiry__trigger{display:inline-flex;align-items:center;justify-content:center;padding:.7rem 1.5rem;border:none;border-radius:var(--weline-radius-md,6px);background:var(--weline-theme-primary,#333);color:var(--weline-theme-on-primary,#fff);font-size:var(--weline-font-size-sm,.875rem);font-weight:600;cursor:pointer}.weline-inquiry__trigger:hover{background:var(--weline-theme-primary-hover,var(--weline-theme-primary,#333))}.weline-inquiry__message{color:var(--weline-theme-text-muted,#666);font-size:var(--weline-font-size-sm,.875rem)}.weline-inquiry__field--country{gap:.3rem}.weline-inquiry__field--country .w-address{margin:0}.weline-inquiry__field--checkbox{display:flex;flex-direction:row;flex-wrap:wrap;align-items:center;gap:var(--weline-space-2,.5rem)}.weline-inquiry__field--checkbox input[type=checkbox]{flex:0 0 auto;margin:0}.weline-inquiry__field--checkbox label{margin:0}.weline-inquiry__field--checkbox small{flex-basis:100%}.weline-inquiry__honeypot{position:absolute;left:-9999px}.weline-inquiry__captcha{margin:.25rem 0 1rem}.weline-inquiry__message{min-height:1.25em}</style>';
    }

    private function css(string $css): string
    {
        $css = str_replace('</style', '', $css);
        return trim($css) === '' ? '' : '<style data-inquiry-style>' . $css . '</style>';
    }

    private function script(string $id, string $code, string $selector, string $customJs, string $mode, string $skin = ''): string
    {
        $config = json_encode([
            'id' => $id,
            'code' => $code,
            'website_id' => $this->websiteId(),
            'mode' => $mode,
            'skin' => $skin,
            'selector' => $this->normalizeTriggerSelector($selector),
            'triggerLabel' => (string)__('获取报价'),
            'allowJs' => $this->trustedJsAllowed(),
            'customJs' => $customJs,
            'addressLoader' => $this->addressAssetUrl(self::ADDRESS_LOADER_SOURCE),
            'addressScript' => $this->addressAssetUrl(self::ADDRESS_SCRIPT_SOURCE),
            'addressSourceUrl' => (string)w_url('/shipping/frontend/region/list'),

            'captchaEnabled' => $this->captchaEnabled(),
            'captchaModule' => 'captchaLazy',
            'captchaModulePath' => $this->captchaEnabled() ? LazyCaptchaClientRuntime::resolveScriptUrl() : '',
            'captchaIntent' => InquirySubmissionCaptchaGuard::INTENT,
            'loading' => (string)__('正在加载表单…'),
            'failed' => (string)__('表单加载失败，请稍后重试。'),
            'submitted' => (string)__('提交成功'),
            'submitFailed' => (string)__('提交失败，请稍后重试。'),
            'captchaFailed' => (string)__('人机验证失败或已过期，请重试'),
            'captchaLoadFailed' => (string)__('人机验证加载失败，请稍后重试'),
            'countryRequired' => (string)__('请选择国家 / 地区'),
            'close' => (string)__('关闭'),
            // Prefer storefront URL/runtime locale over browser navigator language.
            'locale' => $this->requestLocale(),
        ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?: '{}';

        $js = <<<'JS'
(function(c){
var root=document.getElementById(c.id);if(!root)return;
var modal=root.querySelector("[data-inquiry-modal]"),body=root.querySelector("[data-inquiry-body]"),loaded=null,pending=null,customRan=false,addressBooted=false;
var el=function(t,a,x){var n=document.createElement(t);Object.keys(a||{}).forEach(function(k){if(k==="class")n.className=a[k];else if(k==="text")n.textContent=a[k];else n.setAttribute(k,a[k])});if(x!==undefined)n.textContent=x;return n};
var text=function(v){return v==null?"":String(v)};
var locale=function(){
  var fromConfig=text(c.locale).trim();
  if(fromConfig)return fromConfig;
  var runtime=(window.Weline&&Weline.config&&(Weline.config.currentLang||(Weline.config.api&&Weline.config.api.locale)))||"";
  if(runtime)return String(runtime).replace("-","_");
  var htmlLang=(document.documentElement.getAttribute("data-lang")||document.documentElement.getAttribute("data-local")||"").replace("-","_");
  if(htmlLang)return htmlLang;
  var v=(navigator.language||"").replace("-","_");
  return v==="zh_CN"?"zh_Hans_CN":(v==="zh_TW"?"zh_Hant_TW":v);
};
var fieldId=function(k){return c.id+"-"+String(k).replace(/[^A-Za-z0-9_-]/g,"-")};
var safeType=function(t){return ["text","email","tel","number","date","url"].indexOf(t)>=0?t:"text"};
var showMessage=function(v){body.replaceChildren(el("p",{class:"weline-inquiry__message"},v))};
function ensureAddressLoader(onReady){
  var done=function(){
    if(typeof onReady==="function"){onReady();}
    addressBooted=true;
  };
  if(document.querySelector('script[data-inquiry-address-direct="1"]')){
    var tries=0;(function waitBoot(){
      if(window.WelineThemeAddress&&typeof window.WelineThemeAddress.boot==="function"){
        done();
        return;
      }
      if(++tries>80)return;
      setTimeout(waitBoot,25);
    })();
    return;
  }
  // Always inject a cache-busted address.js so sticky deploy assetVersion cannot keep an old module.
  // Never fall back to DEV-shaped /Weline/*/view/statics/ (PROD 404).
  if(!c.addressScript){return;}
  var s=document.createElement("script");
  s.src=c.addressScript;
  s.defer=true;
  s.setAttribute("data-inquiry-address-direct","1");
  s.setAttribute("data-no-extract","true");
  s.onload=function(){
    var tries=0;(function waitBoot(){
      if(window.WelineThemeAddress&&typeof window.WelineThemeAddress.boot==="function"){
        done();
        return;
      }
      if(++tries>80)return;
      setTimeout(waitBoot,25);
    })();
  };
  document.head.appendChild(s);
}
function addField(form,field,copy){
  var key=text(field.key),type=text(field.type),required=!!field.required;
  if(!key)return;
  // Companion region keys are owned by the country address widget.
  if((type==="text"||type==="hidden")&&(key==="province"||key==="city"||key==="district")&&form.querySelector("[data-inquiry-country-field]")){
    return;
  }
  var wrap=el("div",{class:"weline-inquiry__field"}),id=fieldId(key),name="values["+key+"]",input;
  wrap.classList.add("weline-inquiry__field--"+type);
  if(type==="textarea"||type==="file"||type==="checkbox"||type==="radio"){wrap.classList.add("weline-inquiry__field--wide");}
  if(type==="country"){
    wrap.className="weline-inquiry__field weline-inquiry__field--country";
    wrap.setAttribute("data-inquiry-country-field","1");
    if(required)wrap.setAttribute("data-inquiry-country-required","1");
    var addr=el("div",{class:"w-address"});
    var labelText=text(copy.label||key)+(required?" *":"");
    var countryCatalog=(field.validation&&field.validation.catalog)||"global";
    if(countryCatalog!=="global"){countryCatalog="installed";}
    var levels=((field.validation&&field.validation.levels)||"country|province|city|district").split("|").map(function(v){return String(v||"").trim()}).filter(Boolean);
    if(!levels.length){levels=["country","province","city","district"]}
    var levelNames={};
    levels.forEach(function(level){
      levelNames[level]=level==="country"?name:("values["+level+"]");
    });
    var levelLabels={
      country:labelText,
      province:text((copy.levels&&copy.levels.province)||"省份"),
      city:text((copy.levels&&copy.levels.city)||"城市"),
      district:text((copy.levels&&copy.levels.district)||"区县"),
      selectCountry:text(copy.placeholder||"")
    };
    addr.setAttribute("data-catalog",countryCatalog);
    addr.setAttribute("data-address-config",JSON.stringify({
      for:levels.join("|"),
      code:"inquiry-"+c.id+"-"+key,
      names:levelNames,
      labels:levelLabels,
      filters:{},
      sourceUrl:c.addressSourceUrl||"",
      searchable:true,
      cascade:true,
      catalog:countryCatalog,
      selection:"single"
    }));
    // Defer data-w-address until the cache-busted address.js is ready, so a sticky older
    // module (header/checkout) cannot mount this field with installed/province catalog first.
    wrap.appendChild(addr);
    form.appendChild(wrap);
    ensureAddressLoader(function(){
      addr.setAttribute("data-w-address","1");
      if(window.WelineThemeAddress&&typeof window.WelineThemeAddress.boot==="function"){
        window.WelineThemeAddress.boot();
      }
    });
    return;
  }
  var label=el("label",{for:id},text(copy.label||key)+(required?" *":""));
  wrap.appendChild(label);
  if(copy.help)wrap.appendChild(el("small",{},text(copy.help)));
  if(type==="textarea"){input=el("textarea",{id:id,name:name});input.placeholder=text(copy.placeholder)}
  else if(type==="select"){input=el("select",{id:id,name:name});input.appendChild(el("option",{value:""},text(copy.empty_option||"")));(field.options||[]).forEach(function(o){var value=text(o.value),option=el("option",{value:value},text((copy.options||{})[value]||value));input.appendChild(option)})}
  else if(type==="radio"){input=el("div",{class:"weline-inquiry__choices"});(field.options||[]).forEach(function(o,i){var value=text(o.value),choice=el("label",{}),radio=el("input",{type:"radio",name:name,value:value,id:id+"-"+i});if(required)radio.required=true;choice.appendChild(radio);choice.appendChild(document.createTextNode(" "+text((copy.options||{})[value]||value)));input.appendChild(choice)})}
  else if(type==="checkbox"){input=el("input",{id:id,type:"checkbox",name:"values["+key+"][]",value:"1"})}
  else if(type==="file"){input=el("input",{id:id,type:"file",name:name,"data-inquiry-file":"1"})}
  else{input=el("input",{id:id,type:safeType(type),name:name});input.placeholder=text(copy.placeholder)}
  if(required&&type!=="radio")input.required=true;
  if(field.pattern&&typeof input.pattern!=="undefined")input.pattern=text(field.pattern);
  wrap.appendChild(input);
  // 复选框的阅读顺序是「方框 + 文案」：label 先建、input 后建，这里交换 DOM 顺序。
  if(type==="checkbox"){wrap.insertBefore(input,label);}
  form.appendChild(wrap);
}
function addCaptchaHost(form){
  if(!c.captchaEnabled)return null;
  var host=el("div",{class:"weline-captcha-lazy-host weline-inquiry__captcha"});
  host.setAttribute("data-weline-captcha-lazy","1");
  host.setAttribute("data-challenge-route","weline_captcha/frontend/challenge");
  host.setAttribute("data-form-id",form.id||((c.id||"inquiry")+"-form"));
  host.setAttribute("data-intent",c.captchaIntent||"inquiry.submit");
  host.setAttribute("data-captcha-mode","lazy");
  // 2026-12-13: 不再硬编码 data-prefer=local_image。域名白名单未配置时服务端路由器
  // 自行回落 local_image；已正确配置 Google Enterprise 的站点应拿到评分验证挑战。
  form.appendChild(host);
  return host;
}
var captchaModulePromise=null;
function resolveCaptchaRuntime(loaded){
  var m=(window.Weline&&window.Weline.Captcha&&window.Weline.Captcha.__runtime==="captcha-lazy")?window.Weline.Captcha:((loaded&&loaded.__runtime==="captcha-lazy")?loaded:window.Weline.Captcha);
  if(m&&typeof m.boot==="function"){try{m.boot(root);}catch(e){}}
  return m||null;
}
function ensureCaptchaModule(){
  if(!c.captchaEnabled)return Promise.resolve(null);
  if(window.Weline&&window.Weline.Captcha&&window.Weline.Captcha.__runtime==="captcha-lazy"){
    return Promise.resolve(window.Weline.Captcha);
  }
  if(!captchaModulePromise){
    var moduleName=c.captchaModule||"captchaLazy";
    captchaModulePromise=Promise.resolve().then(function(){
      if(!window.Weline||typeof window.Weline.load!=="function"){throw new Error("captcha_module");}
      var modulePath=text(c.captchaModulePath||"");
      return window.Weline.load(moduleName,modulePath||null);
    }).then(resolveCaptchaRuntime,function(err){
      captchaModulePromise=null;
      throw err;
    });
  }
  return captchaModulePromise;
}
function mountInquiryForm(form){
  if(!form)return;
  if(window.Weline&&window.Weline.Form&&typeof window.Weline.Form.mount==="function"){window.Weline.Form.mount(form);}
}
function ensureInquiryCaptcha(form){
  if(!c.captchaEnabled||!(form instanceof HTMLFormElement))return Promise.resolve();
  return ensureCaptchaModule().then(function(Captcha){
    if(!Captcha||typeof Captcha.ensure!=="function"){throw new Error("captcha_load");}
    var host=form.querySelector("[data-weline-captcha-lazy]");
    var existing=form.querySelector("[data-weline-captcha-provider], .weline-captcha");
    return Promise.resolve(Captcha.ensure(host||existing||form,false)).then(function(){mountInquiryForm(form);});
  });
}
function captchaPayload(dataForm){
  return {
    captcha_provider:text(dataForm.get("captcha_provider")),
    captcha_token:text(dataForm.get("captcha_token")),
    captcha_response:text(dataForm.get("captcha_response")),
    captcha_action:text(dataForm.get("captcha_action"))
  };
}
function render(data){
  var copy=data.copy||{},schema=data.schema||{},form=el("form",{class:"weline-inquiry__form",novalidate:"novalidate"});
  form.id=(c.id||"inquiry")+"-form";
  form.setAttribute("data-weline-form-intent",c.captchaIntent||"inquiry.submit");
  body.replaceChildren();
  body.appendChild(el("h2",{class:"weline-inquiry__title"},text(copy.title||(data.form||{}).name||"")));
  if(copy.description)body.appendChild(el("p",{class:"weline-inquiry__description"},text(copy.description)));
  form.appendChild(el("input",{type:"text",name:"company_website",tabindex:"-1",autocomplete:"off",class:"weline-inquiry__honeypot","aria-hidden":"true"}));
  (schema.fields||[]).forEach(function(f){if(f&&typeof f==="object")addField(form,f,(copy.fields||{})[f.key]||{})});
  var message=el("p",{class:"weline-inquiry__message","aria-live":"polite"}),submit=el("button",{type:"submit",class:"weline-inquiry__submit"},text(copy.submit_label||"Submit"));
  addCaptchaHost(form);
  form.appendChild(message);form.appendChild(submit);body.appendChild(form);
  if(window.WelineThemeAddress&&typeof window.WelineThemeAddress.boot==="function"){window.WelineThemeAddress.boot();addressBooted=true;}
  mountInquiryForm(form);
  if(c.captchaEnabled){ensureInquiryCaptcha(form).catch(function(){});}
  form.addEventListener("weline:form:verification-error",function(){message.textContent=c.captchaLoadFailed||c.submitFailed;});
  var submitKey="",submitting=false;
  form.addEventListener("submit",function(e){
    e.preventDefault();
    if(submitting||form.dataset.inquirySubmitting==="1")return;
    if(c.captchaEnabled&&form.dataset.welineCaptchaPending==="1")return;
    // 2026-12-13 D9 fix: XHR submissions never pass through Weline.Form's native-submit
    // pipeline, so nothing dispatched weline:form:prepare-submit and remote captcha
    // providers (google_enterprise/tencent) never got a chance to mint their token —
    // every inquiry XHR went out with an empty captcha_response and failed server-side
    // with google_empty_token. Mirror customer-service.js ensureRemoteBindCaptchaToken:
    // dispatch prepare-submit ourselves; when a provider intercepts (sets pending and
    // preventDefaults), it will mint the token async and re-requestSubmit the form.
    if(c.captchaEnabled){
      var providerNode=form.querySelector("[data-weline-captcha-provider]");
      var provider=providerNode?String(providerNode.getAttribute("data-weline-captcha-provider")||""):"";
      var tokenInput=providerNode?providerNode.querySelector("[name=captcha_response]"):null;
      var hasToken=!!(tokenInput&&String(tokenInput.value||"").trim());
      var needsRemoteMint=(provider==="google_enterprise"||provider==="tencent_captcha")&&!hasToken;
      if(needsRemoteMint){
        var prepare=new CustomEvent("weline:form:prepare-submit",{bubbles:true,cancelable:true,detail:{form:form,intent:form.getAttribute("data-weline-form-intent")||c.captchaIntent||"inquiry.submit"}});
        form.dispatchEvent(prepare);
        if(form.dataset.welineCaptchaPending==="1"){return;}
      }
    }
    var countryWraps=form.querySelectorAll('[data-inquiry-country-required="1"]');
    for(var i=0;i<countryWraps.length;i++){
      var hidden=countryWraps[i].querySelector('input[name="values[country]"]')||countryWraps[i].querySelector('input[name^="values["]');
      if(!hidden||!String(hidden.value||"").trim()){message.textContent=c.countryRequired||"Please select country / region";return;}
    }
    submit.disabled=true;
    submitting=true;
    form.dataset.inquirySubmitting="1";
    Promise.resolve().then(function(){return ensureInquiryCaptcha(form);}).then(function(){
      var values={},dataForm=new FormData(form);
      dataForm.forEach(function(v,k){if(typeof File!=="undefined"&&v instanceof File){return;}var m=/^values\[([^\]]+)\](\[\])?$/.exec(k);if(!m)return;if(m[2]){(values[m[1]]||(values[m[1]]=[])).push(v)}else{values[m[1]]=v}});
      if(!submitKey){submitKey=(window.crypto&&crypto.randomUUID)?crypto.randomUUID().replace(/-/g,""):String(Date.now())+Math.random().toString(16).slice(2);}
      var payload={code:c.code,values:values,idempotency_key:submitKey,website_id:Number(c.website_id||0)||0};
      if(c.captchaEnabled){Object.assign(payload,captchaPayload(dataForm));}
      return Promise.resolve().then(function(){return Weline.load("api")}).then(function(api){return api.resource("inquiry").submit(payload)});
    }).then(function(result){
      submitKey="";
      message.textContent=(result&&result.message)||copy.success_message||c.submitted;
      try{form.reset();if(window.WelineThemeAddress&&typeof window.WelineThemeAddress.boot==="function"){window.WelineThemeAddress.boot();}mountInquiryForm(form);}catch(ignore){}
      if(c.captchaEnabled){ensureInquiryCaptcha(form).catch(function(){});}
    }).catch(function(err){
      delete form.dataset.welineCaptchaVerified;
      var rawMsg=(err&&typeof err.message==="string")?err.message.trim():"";
      var msg=(rawMsg==="captcha_load"||rawMsg==="captcha_module")?(c.captchaLoadFailed||c.submitFailed):(rawMsg!==""&&rawMsg.length<200?rawMsg:(c.submitFailed||c.captchaFailed));
      message.textContent=msg;
      if(c.captchaEnabled){form.dispatchEvent(new CustomEvent("weline:captcha:refresh-requested",{bubbles:true,detail:{form:form}}));}
    }).finally(function(){submitting=false;submit.disabled=false;delete form.dataset.inquirySubmitting;});
  });
  if(c.allowJs&&c.customJs&&!customRan){var script=document.createElement("script");script.text=c.customJs;root.appendChild(script);customRan=true}
}
function ensure(){
  if(loaded)return Promise.resolve(loaded);
  if(pending)return pending;
  showMessage(c.loading);
  pending=Promise.resolve().then(function(){return Weline.load("api")}).then(function(api){return api.resource("inquiry").schema({code:c.code,locale:locale()})}).then(function(data){loaded=data;render(data);return data}).catch(function(error){showMessage(c.failed);throw error}).finally(function(){pending=null});
  return pending;
}
function open(){if(modal)modal.hidden=false;ensure().catch(function(){})}
function close(){if(modal&&c.mode!=="inline")modal.hidden=true}
root.querySelectorAll("[data-inquiry-close]").forEach(function(button){button.addEventListener("click",close)});
if(root.__inquiryDelegatedBound!==true){
  root.__inquiryDelegatedBound=true;
  document.addEventListener("click",function(e){
    if(e.defaultPrevented||!e.target)return;
    var openBtn=e.target.closest?e.target.closest("[data-inquiry-open]"):null;
    if(openBtn&&openBtn.getAttribute("data-inquiry-open")===c.id){e.preventDefault();open();return}
    if(c.selector&&e.target.closest){var hit=null;try{hit=e.target.closest(c.selector)}catch(ignore){}if(hit){e.preventDefault();open()}}
  });
}
if(c.mode!=="inline"&&c.selector){
  var selectorSeen=false;
  try{selectorSeen=!!document.querySelector(c.selector)}catch(ignore){}
  if(!selectorSeen){
    var ensureFallbackTrigger=function(){
      if(!root||root.querySelector(".weline-inquiry__trigger"))return;
      var found=false;try{found=!!document.querySelector(c.selector)}catch(ignore){}
      if(found)return;
      var btn=el("button",{type:"button",class:"weline-inquiry__trigger","data-inquiry-open":c.id},text(c.triggerLabel||"Contact us"));
      var modalNode=root.querySelector("[data-inquiry-modal]");
      root.insertBefore(btn,modalNode||null);
    };
    setTimeout(ensureFallbackTrigger,300);
    setTimeout(ensureFallbackTrigger,1500);
  }
}
if(c.mode==="inline")ensure().catch(function(){})
})
JS;

        return '<script>' . $js . '(' . $config . ');</script>';
    }

    private function normalizeTriggerSelector(string $selector): string
    {
        $selector = trim($selector);
        if ($selector === '' || mb_strlen($selector) > 200 || preg_match('/[<>{}\x00-\x1f]/', $selector) === 1) {
            return '';
        }

        return $selector;
    }

    private function trustedJsAllowed(): bool
    {
        return (bool)$this->config->getConfig('allow_trusted_widget_js', 'Weline_Inquiry', ConfigReader::area_BACKEND, false);
    }

    private function captchaEnabled(): bool
    {
        return RegistryModulePresence::isActivePresent('Weline_Captcha');
    }

    private function requestLocale(): string
    {
        $locale = trim((string)WelineEnv::getLang());
        if ($locale === '' || strtolower($locale) === 'default') {
            return 'zh_Hans_CN';
        }

        return str_replace('-', '_', $locale);
    }

    /**
     * Resolve storefront static URL via fetchTagSource (PROD /static/theme/...).
     * Never emit DEV-shaped /Weline/Module/view/statics/ fallbacks.
     */
    private function addressAssetUrl(string $moduleSource): string
    {
        try {
            /** @var Template $template */
            $template = ObjectManager::getInstance(Template::class);
            $url = trim((string)$template->fetchTagSource(DataInterface::dir_type_STATICS, $moduleSource));
            if ($url === '') {
                return '';
            }
            $bust = self::ADDRESS_ASSET_BUST;
            return $url . (str_contains($url, '?') ? '&' : '?') . 'v=' . $bust;
        } catch (\Throwable) {
            return '';
        }
    }
}
