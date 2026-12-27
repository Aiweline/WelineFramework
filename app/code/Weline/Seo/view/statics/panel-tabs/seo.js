(function (window, document) {
  "use strict";

  var TAB_ID = "seo";
  var CONTRACT_VERSION = "weline-panel-seo/v1";
  var COMMAND = "weline-panel:seo";

  var state = {
    root: null,
    toolbarEl: null,
    containerEl: null,
    rawReport: null,
    mountPromise: null
  };

  function normalizeSeoReport(raw) {
    var output = {};
    if (raw && typeof raw === "object") {
      Object.keys(raw).forEach(function (key) {
        output[key] = raw[key];
      });
    }
    output.success = true;
    output.contractVersion = CONTRACT_VERSION;
    output.command = COMMAND;
    return output;
  }

  function renderMessage(container, text, isError) {
    container.innerHTML = "";
    var node = document.createElement("div");
    node.className = isError
      ? "weline-seo-tab-state weline-seo-tab-state--error"
      : "weline-seo-tab-state";
    node.textContent = text;
    container.appendChild(node);
  }

  function resolveLabels(ctx) {
    if (ctx && ctx.labels && typeof ctx.labels === "object") {
      return ctx.labels;
    }
    if (ctx && ctx.manifest && ctx.manifest.labels && typeof ctx.manifest.labels === "object") {
      return ctx.manifest.labels;
    }
    return {};
  }

  function ensureNodes(root) {
    if (state.root !== root || !state.toolbarEl || !state.containerEl) {
      root.innerHTML = "";
      var toolbarEl = document.createElement("div");
      toolbarEl.setAttribute("data-weline-seo-tab-toolbar", "1");
      toolbarEl.className = "weline-seo-tab-toolbar";

      var containerEl = document.createElement("div");
      containerEl.setAttribute("data-weline-seo-tab-container", "1");
      containerEl.className = "weline-seo-tab-container";

      root.appendChild(toolbarEl);
      root.appendChild(containerEl);
      state.root = root;
      state.toolbarEl = toolbarEl;
      state.containerEl = containerEl;
      state.rawReport = null;
    }
    return state;
  }

  function mount(root, ctx) {
    ctx = ctx || {};
    var host = root && root.nodeType === 1 ? root : (ctx.root || null);
    if (!host || host.nodeType !== 1) {
      return Promise.reject(new Error("SEO Tab 挂载容器不存在。"));
    }

    if (state.mountPromise && state.root === host) {
      return state.mountPromise;
    }

    var labels = resolveLabels(ctx);
    var inspectorJs = String(labels.inspector_js || "").trim();
    var inspectorCss = String(labels.inspector_css || "").trim();
    var nodes = ensureNodes(host);

    if (!inspectorJs || !inspectorCss || typeof ctx.loadAsset !== "function") {
      var configError = new Error(labels.load_failed || "SEO 静态资源入口未配置。");
      renderMessage(nodes.containerEl, configError.message, true);
      return Promise.reject(configError);
    }

    renderMessage(nodes.containerEl, labels.loading || "正在加载 SEO 诊断…", false);

    state.mountPromise = Promise.resolve()
      .then(function () {
        return ctx.loadAsset({ js: inspectorJs, css: inspectorCss });
      })
      .then(function () {
        if ((ctx.signal && ctx.signal.aborted) || state.containerEl !== nodes.containerEl || !nodes.containerEl.parentNode) {
          return normalizeSeoReport(state.rawReport);
        }
        var inspector = window.__WELINE_SEO_INSPECTOR__;
        if (!inspector || typeof inspector.renderInto !== "function") {
          throw new Error("SEO inspector 已加载但未暴露 renderInto API。");
        }
        nodes.containerEl.innerHTML = "";
        state.rawReport = inspector.renderInto(nodes.containerEl, {
          toolbarContainer: nodes.toolbarEl,
          query: function (operation, params) {
            return ctx.query(operation, params);
          }
        });
        return normalizeSeoReport(state.rawReport);
      })
      .catch(function (error) {
        if (!ctx.signal || !ctx.signal.aborted) {
          renderMessage(
            nodes.containerEl,
            (error && error.message) || labels.load_failed || "SEO 诊断加载失败",
            true
          );
        }
        state.mountPromise = null;
        throw error;
      });

    return state.mountPromise;
  }

  function unmount() {
    if (state.toolbarEl && state.toolbarEl.parentNode) {
      state.toolbarEl.parentNode.removeChild(state.toolbarEl);
    }
    if (state.containerEl && state.containerEl.parentNode) {
      state.containerEl.parentNode.removeChild(state.containerEl);
    }
    state.root = null;
    state.toolbarEl = null;
    state.containerEl = null;
    state.mountPromise = null;
  }

  function report() {
    var raw = state.rawReport;
    var inspector = window.__WELINE_SEO_INSPECTOR__;
    if (inspector && typeof inspector.report === "function") {
      raw = inspector.report();
    }
    return normalizeSeoReport(raw);
  }

  if (window.WelinePanelRegistry && typeof window.WelinePanelRegistry.define === "function") {
    window.WelinePanelRegistry.define(TAB_ID, {
      mount: mount,
      unmount: unmount,
      report: report
    });
  }
})(window, document);
