/**
 * Weline_MroParts — Blender 压缩 3D 爆炸图前端播放器（Three.js r169 + GLTFLoader + DRACOLoader）
 *
 * 加载 Blender 导出的 Draco 压缩 .glb，提供：
 * - 自动爆炸入场动画（可暂停/重播），0–100% 爆炸滑块，合体/爆炸预设与复位视角
 * - 自动旋转开关、件号标签与装配引导线开关
 * - 3D 射线拾取（点击锁定、hover 预览），HTML 件号引线徽章（data-part-number / aria-label / title）
 * - 与右侧预览卡、下方 BOM 文本表、RFQ 预填双向联动
 * - WebGL 不可用或模型加载失败时保留 Blender 渲染海报与 BOM 表兜底
 */
import * as THREE from 'three';
import { OrbitControls } from 'three/addons/controls/OrbitControls.js';
import { GLTFLoader } from 'three/addons/loaders/GLTFLoader.js';
import { DRACOLoader } from 'three/addons/loaders/DRACOLoader.js';
import { RoomEnvironment } from 'three/addons/environments/RoomEnvironment.js';

const registry = {
    instances: [],
    byRoot: new WeakMap(),
    ready: null,
};

function escapeHtml(value) {
    return String(value == null ? '' : value)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}

function easeInOutCubic(t) {
    return t < 0.5 ? 4 * t * t * t : 1 - Math.pow(-2 * t + 2, 3) / 2;
}

function formatKindLabel(kind, name) {
    const raw = String(kind || '').trim().toLowerCase().replace(/[\s-]+/g, '_');
    const map = {
        o_ring: 'O-Ring',
        oil_seal: 'Shaft Lip Seal',
        lip_seal: 'Shaft Lip Seal',
        backup_ring: 'Backup Ring',
        piston_ring: 'Piston Seal Ring',
        packing: 'Packing Seal',
        foam_gasket: 'Foam Housing Gasket',
        gasket: 'Flat Gasket',
        gasket_set: 'Gasket Set',
        gasket_kit: 'Gasket & O-Ring Kit',
        seal_kit: 'Seal Kit'
    };
    if (map[raw]) return map[raw];
    const n = String(name || '').toLowerCase();
    if (n.includes('o-ring')) return 'O-Ring';
    if (n.includes('oil seal') || n.includes('lip seal')) return 'Shaft Lip Seal';
    if (n.includes('gasket')) return 'Gasket';
    if (n.includes('kit')) return 'Seal Kit';
    return '';
}

class MroExplodedViewer {
    constructor(root) {
        this.root = root;
        this.stage = root.querySelector('[data-mro-3d-stage]');
        this.canvasHost = root.querySelector('[data-mro-3d-canvas-host]');
        this.labelsHost = root.querySelector('[data-mro-3d-labels]');
        this.poster = root.querySelector('[data-mro-3d-poster]');
        this.progressBar = root.querySelector('[data-mro-3d-progress-bar]');
        this.statusText = root.querySelector('[data-mro-3d-status-text]');
        this.loadingOverlay = root.querySelector('[data-mro-3d-loading]');
        this.slider = root.querySelector('[data-mro-3d-slider]');
        this.playBtn = root.querySelector('[data-mro-3d-play]');
        this.resetBtn = root.querySelector('[data-mro-3d-reset]');
        this.rotateBtn = root.querySelector('[data-mro-3d-rotate]');
        this.labelsBtn = root.querySelector('[data-mro-3d-labels-btn]');
        this.linesBtn = root.querySelector('[data-mro-3d-lines-btn]');
        this.assembleBtn = root.querySelector('[data-mro-3d-assemble]');
        this.explodeBtn = root.querySelector('[data-mro-3d-explode]');
        this.previewEl = root.querySelector('#mro-hotspot-preview') || document.getElementById('mro-hotspot-preview');

        this.modelUrl = root.dataset.modelUrl || '';
        this.dracoPath = root.dataset.dracoPath || '';
        this.eqModel = root.dataset.equipmentModel || '';
        this.systemLabel = root.dataset.systemLabel || '';
        this.bomCount = parseInt(root.dataset.bomCount || '0', 10) || 0;

        this.loaded = false;
        this.error = null;
        this.factor = 0;
        this.anim = null;
        this.lockedOem = null;
        this.hoverOem = null;
        this.autoRotate = false;
        this.labelsVisible = true;
        this.linesVisible = true;

        this.explodables = [];
        this.partGroups = [];
        this.partsByOem = new Map();
        this.contextGroups = [];
        this.disposables = [];

        this.pointerNdc = new THREE.Vector2(-2, -2);
        this.pointerDirty = false;
        this.pointerDownPos = null;
        this.raycaster = new THREE.Raycaster();
        this.clock = new THREE.Clock();
        this.disposed = false;

        const pageScope = this.root.closest('[data-mro-page]') || document;
        this.rows = Array.from(pageScope.querySelectorAll('.mro-bom-row'));
        this.bindStaticUi();
    }

    bindStaticUi() {
        // BOM 行点击 → 3D 选中与聚焦；原有 RFQ / 详情链接保持原生跳转
        this.rows.forEach((row) => {
            row.style.cursor = 'pointer';
            row.addEventListener('click', (ev) => {
                if (ev.target && ev.target.closest('a, button')) {
                    return;
                }
                const oem = row.getAttribute('data-oem') || '';
                if (!oem) return;
                this.selectOem(this.lockedOem === oem ? null : oem, true);
            });
            row.addEventListener('mouseenter', () => {
                const oem = row.getAttribute('data-oem') || '';
                if (this.lockedOem === null) {
                    this.applySelectionHighlight(oem);
                    this.updatePreviewCard(oem, false);
                }
            });
            row.addEventListener('mouseleave', () => {
                if (this.lockedOem === null) {
                    this.applySelectionHighlight(null);
                    this.updatePreviewCard(null, false);
                }
            });
        });

        if (this.slider) {
            this.slider.addEventListener('input', () => {
                this.stopAnimation();
                this.setExplode(parseFloat(this.slider.value) / 100);
            });
        }
        if (this.playBtn) {
            this.playBtn.addEventListener('click', () => {
                if (this.anim) {
                    this.stopAnimation();
                } else {
                    this.playExplode(true);
                }
            });
        }
        if (this.resetBtn) {
            this.resetBtn.addEventListener('click', () => this.resetView());
        }
        if (this.rotateBtn) {
            this.rotateBtn.addEventListener('click', () => {
                this.autoRotate = !this.autoRotate;
                if (this.controls) this.controls.autoRotate = this.autoRotate;
                this.rotateBtn.setAttribute('aria-pressed', this.autoRotate ? 'true' : 'false');
                this.rotateBtn.classList.toggle('is-on', this.autoRotate);
            });
        }
        if (this.labelsBtn) {
            this.labelsBtn.addEventListener('click', () => {
                this.labelsVisible = !this.labelsVisible;
                this.labelsBtn.setAttribute('aria-pressed', this.labelsVisible ? 'true' : 'false');
                this.labelsBtn.classList.toggle('is-on', this.labelsVisible);
                if (this.labelsHost) this.labelsHost.hidden = !this.labelsVisible;
            });
        }
        if (this.linesBtn) {
            this.linesBtn.addEventListener('click', () => {
                this.linesVisible = !this.linesVisible;
                this.linesBtn.setAttribute('aria-pressed', this.linesVisible ? 'true' : 'false');
                this.linesBtn.classList.toggle('is-on', this.linesVisible);
                if (this.leaderLines) this.leaderLines.visible = this.linesVisible;
            });
        }
        if (this.assembleBtn) {
            this.assembleBtn.addEventListener('click', () => {
                this.stopAnimation();
                this.setExplode(0);
            });
        }
        if (this.explodeBtn) {
            this.explodeBtn.addEventListener('click', () => {
                this.stopAnimation();
                this.setExplode(1);
            });
        }
        document.addEventListener('keydown', (ev) => {
            if (ev.key === 'Escape' && this.lockedOem !== null) {
                this.selectOem(null, false);
            }
        });
    }

    async start() {
        this.setStatus('Preparing WebGL 3D viewer…');
        try {
            this.initRendererAndScene();
        } catch (err) {
            this.failGracefully('WebGL is unavailable in this browser. Showing the Blender rendered poster.', err);
            return this;
        }

        if (!this.modelUrl) {
            this.failGracefully('No 3D model URL configured. Showing the BOM table and poster.');
            return this;
        }

        const loader = new GLTFLoader();
        const draco = new DRACOLoader();
        draco.setDecoderPath(this.dracoPath);
        draco.setDecoderConfig({ type: 'wasm' });
        draco.setWorkerLimit(2);
        loader.setDRACOLoader(draco);
        this.dracoLoader = draco;

        try {
            const gltf = await new Promise((resolve, reject) => {
                loader.load(
                    this.modelUrl,
                    (g) => resolve(g),
                    (evt) => {
                        const ratio = evt && evt.lengthComputable && evt.total > 0
                            ? evt.loaded / evt.total
                            : (evt && evt.loaded && this.expectedBytes ? Math.min(0.98, evt.loaded / this.expectedBytes) : null);
                        if (ratio !== null && this.progressBar) {
                            this.progressBar.style.width = Math.round(ratio * 100) + '%';
                        }
                        if (ratio !== null) {
                            this.setStatus('Loading Draco 3D model… ' + Math.round(ratio * 100) + '%');
                        }
                    },
                    (err) => reject(err || new Error('Failed to load 3D model'))
                );
            });
            this.buildModelGraph(gltf.scene);
            this.loaded = true;
            this.root.dataset.mro3dState = 'ready';
            this.root.dataset.mro3dLoaded = 'true';
            if (this.loadingOverlay) this.loadingOverlay.hidden = true;
            if (this.poster) this.poster.classList.add('is-hidden');
            this.setStatus('Ready — Blender GLB (Draco) · drag to rotate, click seals to inspect');

            this.resize();
            this.startLoop();
            // 自动播放爆炸入场动画（尊重减少动态效果偏好）
            const reduceMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
            if (reduceMotion) {
                this.setExplode(0.78);
            } else {
                this.setExplode(0.05);
                this.playExplode(true, 0.78, 2400);
            }
        } catch (err) {
            this.failGracefully('3D model failed to load. Showing Blender rendered poster and BOM.', err);
        }
        return this;
    }

    expectedBytes() {
        return parseInt(this.root.dataset.modelBytes || '0', 10) || 0;
    }

    initRendererAndScene() {
        const width = Math.max(320, this.canvasHost.clientWidth || 800);
        const height = Math.max(300, this.canvasHost.clientHeight || 540);

        this.scene = new THREE.Scene();
        // 浅色工程工作台背景：黑色 NBR / 深绿 HNBR / 炭黑件轮廓清晰可辨
        this.scene.background = new THREE.Color(0xe8eef6);

        this.camera = new THREE.PerspectiveCamera(36, width / height, 0.05, 500);
        this.camera.position.set(12, 9, 14);

        this.renderer = new THREE.WebGLRenderer({ antialias: true, alpha: false, powerPreference: 'high-performance' });
        this.renderer.setPixelRatio(Math.min(window.devicePixelRatio || 1, 2));
        this.renderer.setSize(width, height, false);
        this.renderer.outputColorSpace = THREE.SRGBColorSpace;
        this.renderer.toneMapping = THREE.ACESFilmicToneMapping;
        this.renderer.toneMappingExposure = 1.04;
        this.renderer.domElement.setAttribute('aria-label', 'Interactive 3D exploded parts diagram');
        this.renderer.domElement.dataset.mro3dCanvas = '1';
        this.canvasHost.appendChild(this.renderer.domElement);

        // PBR 环境反射贴图（无外部 HDR 请求，纯程序生成 RoomEnvironment）
        const pmrem = new THREE.PMREMGenerator(this.renderer);
        const room = new RoomEnvironment();
        this.envTexture = pmrem.fromScene(room, 0.04).texture;
        this.scene.environment = this.envTexture;
        if ('environmentIntensity' in this.scene) this.scene.environmentIntensity = 0.62;
        pmrem.dispose();

        const hemi = new THREE.HemisphereLight(0xffffff, 0x94a3b8, 0.95);
        this.scene.add(hemi);

        const key = new THREE.DirectionalLight(0xffffff, 1.75);
        key.position.set(10, 16, 12);
        this.scene.add(key);

        const rim = new THREE.DirectionalLight(0xdbeafe, 1.05);
        rim.position.set(-12, 8, -10);
        this.scene.add(rim);

        const fill = new THREE.DirectionalLight(0xfef3c7, 0.65);
        fill.position.set(-6, -10, 9);
        this.scene.add(fill);

        this.controls = new OrbitControls(this.camera, this.renderer.domElement);
        this.controls.enableDamping = true;
        this.controls.dampingFactor = 0.075;
        this.controls.rotateSpeed = 0.85;
        this.controls.zoomSpeed = 0.95;
        this.controls.autoRotate = false;
        this.controls.autoRotateSpeed = 1.4;

        // 画布鼠标交互
        const dom = this.renderer.domElement;
        dom.style.touchAction = 'none';
        dom.style.display = 'block';
        dom.addEventListener('pointermove', (ev) => this.onPointerMove(ev));
        dom.addEventListener('pointerdown', (ev) => {
            this.pointerDownPos = { x: ev.clientX, y: ev.clientY };
        });
        dom.addEventListener('pointerup', (ev) => this.onPointerUp(ev));
        dom.addEventListener('pointerleave', () => {
            this.pointerNdc.set(-2, -2);
            this.hoverOem = null;
            this.pointerDirty = true;
            if (this.lockedOem === null) {
                this.applySelectionHighlight(null);
                this.updatePreviewCard(null, false);
            }
        });

        this.resizeObserver = new ResizeObserver(() => this.resize());
        this.resizeObserver.observe(this.stage);
    }

    buildModelGraph(modelRoot) {
        this.modelRoot = modelRoot;
        this.modelRoot.name = 'MRO_3D_Model';
        this.scene.add(this.modelRoot);

        // 装配态记录所有带 explode 属性的节点基准位置
        this.modelRoot.updateMatrixWorld(true);
        this.modelRoot.traverse((obj) => {
            const u = obj.userData || {};
            if (Array.isArray(u.explode) && u.explode.length >= 3) {
                const vec = new THREE.Vector3(Number(u.explode[0]) || 0, Number(u.explode[1]) || 0, Number(u.explode[2]) || 0);
                if (u.role === 'sub' && vec.length() > 0.36) {
                    // 密封包内部子件只做紧凑层次展开：避免散成满屏无法点选的孤立小环
                    vec.setLength(0.36);
                }
                this.explodables.push({
                    node: obj,
                    base: obj.position.clone(),
                    vec,
                });
            }
            if (u.role === 'part' && (u.oem || u.part_number)) {
                this.registerPartGroup(obj);
            } else if (u.role === 'context') {
                this.contextGroups.push(obj);
            }
        });

        this.tuneModelMaterials();

        // 收集每个零件组下的网格（高亮与射线拾取用）
        for (const part of this.partGroups) {
            part.meshes = [];
            part.node.traverse((child) => {
                if (child.isMesh) {
                    part.meshes.push(child);
                    child.userData.mroOwnerPart = part;
                    this.meshToPart = this.meshToPart || new WeakMap();
                    this.meshToPart.set(child, part);
                }
            });
            // 局部锚点：组内所有子件局部包围盒中心
            const box = new THREE.Box3();
            const tmpBox = new THREE.Box3();
            part.node.updateWorldMatrix(true, true);
            const inv = new THREE.Matrix4().copy(part.node.matrixWorld).invert();
            for (const m of part.meshes) {
                if (!m.geometry) continue;
                if (!m.geometry.boundingBox) m.geometry.computeBoundingBox();
                tmpBox.copy(m.geometry.boundingBox).applyMatrix4(m.matrixWorld).applyMatrix4(inv);
                box.union(tmpBox);
            }
            part.localAnchor = box.isEmpty() ? new THREE.Vector3() : box.getCenter(new THREE.Vector3());
            part.labelIndex = this.partGroups.indexOf(part) + 1;
        }

        // 计算装配(0)与全爆炸(1)并集包围盒用于相机取景
        this.applyExplodePositions(0);
        this.modelRoot.updateMatrixWorld(true);
        const box0 = new THREE.Box3().setFromObject(this.modelRoot);
        this.applyExplodePositions(1);
        this.modelRoot.updateMatrixWorld(true);
        const box1 = new THREE.Box3().setFromObject(this.modelRoot);
        const unionBox = box0.clone().union(box1);
        this.applyExplodePositions(0);
        this.modelRoot.updateMatrixWorld(true);

        const sphere = unionBox.getBoundingSphere(new THREE.Sphere());
        const radius = Math.max(1.0, sphere.radius);
        this.boundsCenter = sphere.center.clone();
        this.boundsRadius = radius;

        const fovRad = THREE.MathUtils.degToRad(this.camera.fov);
        const boxSize = unionBox.getSize(new THREE.Vector3());
        const effectiveDim = Math.max(boxSize.x, boxSize.y * 1.1, boxSize.z) / Math.min(1, this.camera.aspect || 1);
        const fitDist = (effectiveDim / (2 * Math.tan(fovRad / 2))) * 0.98;
        this.defaultTarget = this.boundsCenter.clone();
        const viewDir = new THREE.Vector3(14, 12, 18).normalize();
        this.defaultCamPos = this.defaultTarget.clone().addScaledVector(viewDir, fitDist);
        this.camera.position.copy(this.defaultCamPos);
        this.camera.near = Math.max(0.02, radius * 0.01);
        this.camera.far = radius * 30;
        this.camera.updateProjectionMatrix();
        this.controls.target.copy(this.defaultTarget);
        this.controls.minDistance = radius * 0.35;
        this.controls.maxDistance = radius * 6;
        this.controls.update();

        // 地面细网格（浅色工程底）
        const grid = new THREE.GridHelper(radius * 4.5, 28, 0x94a3b8, 0xcbd5e1);
        grid.position.set(this.boundsCenter.x, box0.min.y - radius * 0.12, this.boundsCenter.z);
        grid.material.transparent = true;
        grid.material.opacity = 0.62;
        this.scene.add(grid);
        this.gridHelper = grid;

        // 选中/悬停零件的工程包围线框（小密封件也能一眼定位）
        this.selBox = new THREE.Box3();
        this.selBoxHelper = new THREE.Box3Helper(this.selBox, 0xd97706);
        this.selBoxHelper.material.depthTest = false;
        this.selBoxHelper.material.transparent = true;
        this.selBoxHelper.material.opacity = 0.92;
        this.selBoxHelper.visible = false;
        this.selBoxHelper.frustumCulled = false;
        this.selBoxHelper.renderOrder = 10;
        this.scene.add(this.selBoxHelper);

        // 装配引导线（装配座 → 当前爆炸位置）
        const lineGeo = new THREE.BufferGeometry();
        lineGeo.setAttribute('position', new THREE.BufferAttribute(new Float32Array(this.partGroups.length * 6), 3));
        const lineMat = new THREE.LineBasicMaterial({ color: 0xb45309, transparent: true, opacity: 0.72, depthWrite: false, depthTest: false });
        this.leaderLines = new THREE.LineSegments(lineGeo, lineMat);
        this.leaderLines.frustumCulled = false;
        this.scene.add(this.leaderLines);

        // 创建 HTML 件号徽章
        this.buildPartPins();
        this.updateLeaderLines();
    }

    tuneModelMaterials() {
        if (!this.modelRoot) return;
        const presets = {
            CastIron: [0x2b3138, 0.22, 0.62],
            DarkSteel: [0x444b54, 0.4, 0.5],
            CastAluminum: [0x8f98a3, 0.5, 0.42],
            MachinedSteel: [0xb2bac4, 0.76, 0.28],
            ChromeRod: [0xd5dbe3, 0.88, 0.16],
            BrassFitting: [0xc89b3c, 0.78, 0.3],
            BrandAccentGreen: [0x2d6a31, 0.2, 0.45],
            BrandAccentRed: [0xa82b24, 0.2, 0.45],
            NBR_BlackRubber: [0x1d2128, 0.0, 0.5],
            HNBR_GreenBlack: [0x1f5c3a, 0.0, 0.44],
            FKM_Brown: [0x5c2c1c, 0.0, 0.44],
            PTFE_Ivory: [0xece7da, 0.0, 0.38],
            PU_BlueUrethane: [0x1d6fd1, 0.02, 0.38],
            PU_AmberUrethane: [0xdb831f, 0.02, 0.4],
            FilledPTFE_Teal: [0x2b7f8c, 0.05, 0.38],
            FoamGasket_Charcoal: [0x3b424c, 0.0, 0.88],
            FibreGasket_Tan: [0xcdb082, 0.0, 0.82],
            CopperWasher: [0xc9764a, 0.8, 0.28],
        };
        const seen = new Set();
        this.modelRoot.traverse((obj) => {
            if (!obj.isMesh || !obj.material) return;
            const mats = Array.isArray(obj.material) ? obj.material : [obj.material];
            for (const mat of mats) {
                if (!mat || seen.has(mat.uuid)) continue;
                seen.add(mat.uuid);
                const spec = presets[mat.name];
                if (!spec) continue;
                if (mat.color) mat.color.setHex(spec[0]);
                if ('metalness' in mat) mat.metalness = spec[1];
                if ('roughness' in mat) mat.roughness = spec[2];
                mat.needsUpdate = true;
            }
        });
    }

    updateSelectionHelper() {
        if (!this.selBoxHelper || !this.selBox) return;
        const activeOem = this.lockedOem || this.hoverOem;
        if (!activeOem) {
            this.selBoxHelper.visible = false;
            return;
        }
        const list = this.partsByOem.get(activeOem) || [];
        if (!list.length) {
            this.selBoxHelper.visible = false;
            return;
        }
        this.selBox.makeEmpty();
        const tmp = new THREE.Box3();
        for (const part of list) {
            for (const m of part.meshes) {
                if (!m.geometry) continue;
                if (!m.geometry.boundingBox) m.geometry.computeBoundingBox();
                tmp.copy(m.geometry.boundingBox).applyMatrix4(m.matrixWorld);
                this.selBox.union(tmp);
            }
        }
        const empty = this.selBox.isEmpty();
        this.selBoxHelper.visible = !empty;
        if (!empty) {
            const size = this.selBox.getSize(new THREE.Vector3()).length();
            this.selBox.expandByScalar(Math.max(0.02, size * 0.04));
        }
    }

    registerPartGroup(obj) {
        const u = obj.userData;
        const oem = String(u.oem || u.part_number || '');
        const entry = {
            node: obj,
            oem,
            label: String(u.label || ''),
            pos: String(u.position_no || ''),
            kind: String(u.kind || ''),
            pinEl: null,
            localAnchor: new THREE.Vector3(),
            meshes: [],
        };
        this.partGroups.push(entry);
        if (!this.partsByOem.has(oem)) {
            this.partsByOem.set(oem, []);
        }
        this.partsByOem.get(oem).push(entry);
    }

    buildPartPins() {
        if (!this.labelsHost) return;
        this.labelsHost.innerHTML = '';
        for (const part of this.partGroups) {
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'mro-3d-pin';
            btn.setAttribute('data-part-number', part.oem);
            btn.setAttribute('aria-label', part.oem + (part.label ? ' — ' + part.label : '') + (part.pos ? ' (Pos ' + part.pos + ')' : ''));
            btn.title = part.oem + (part.label ? ' · ' + part.label : '');
            btn.innerHTML = '<span class="mro-3d-pin__oem">' + escapeHtml(part.oem) + '</span>';
            btn.addEventListener('click', (ev) => {
                ev.stopPropagation();
                this.selectOem(this.lockedOem === part.oem ? null : part.oem, false);
            });
            btn.addEventListener('mouseenter', () => {
                if (this.lockedOem === null) {
                    this.applySelectionHighlight(part.oem, true);
                    this.updatePreviewCard(part.oem, false);
                }
            });
            btn.addEventListener('mouseleave', () => {
                if (this.lockedOem === null) {
                    this.applySelectionHighlight(null, false);
                    this.updatePreviewCard(null, false);
                }
            });
            this.labelsHost.appendChild(btn);
            part.pinEl = btn;
        }
    }

    applyExplodePositions(f) {
        for (const item of this.explodables) {
            item.node.position.copy(item.base).addScaledVector(item.vec, f);
        }
    }

    setExplode(factor) {
        this.factor = Math.max(0, Math.min(1, Number(factor) || 0));
        this.applyExplodePositions(this.factor);
        if (this.slider) {
            const pct = Math.round(this.factor * 100);
            this.slider.value = String(pct);
            this.slider.setAttribute('aria-valuenow', String(pct));
        }
        this.root.dataset.mro3dExplode = this.factor.toFixed(4);
        this.root.dataset.mro3dFactor = String(Math.round(this.factor * 100));
        if (this.modelRoot) this.modelRoot.updateMatrixWorld(true);
        this.updateLeaderLines();
        this.updatePins();
    }

    playExplode(fromStart = false, targetFactor = 1, durationMs = 2200) {
        if (!this.loaded) return;
        const from = fromStart ? 0 : this.factor;
        if (fromStart) this.setExplode(0);
        this.anim = {
            from,
            to: targetFactor,
            start: performance.now(),
            duration: durationMs,
        };
        if (this.playBtn) {
            this.playBtn.textContent = 'Pause';
            this.playBtn.classList.add('is-on');
            this.playBtn.setAttribute('aria-pressed', 'true');
        }
    }

    stopAnimation() {
        this.anim = null;
        if (this.playBtn) {
            this.playBtn.textContent = '▶ Play Explode';
            this.playBtn.classList.remove('is-on');
            this.playBtn.setAttribute('aria-pressed', 'false');
        }
    }

    resetView() {
        if (!this.camera || !this.controls || !this.defaultCamPos) return;
        this.camera.position.copy(this.defaultCamPos);
        this.controls.target.copy(this.defaultTarget);
        this.controls.update();
    }

    selectOem(oem, focusCamera = false) {
        const clean = oem ? String(oem) : null;
        this.lockedOem = clean;
        this.applySelectionHighlight(clean, false);
        this.updatePreviewCard(clean, true);

        if (clean && focusCamera && this.loaded) {
            const list = this.partsByOem.get(clean) || [];
            if (list.length > 0) {
                // 平滑把视角目标往零件方向拉近一部分，但限制在总成中心合理半径内，避免连点后跑偏总成
                const world = new THREE.Vector3();
                list[0].node.getWorldPosition(world);
                const desired = this.controls.target.clone().lerp(world, 0.45);
                const offset = desired.clone().sub(this.defaultTarget);
                const maxOffset = (this.boundsRadius || 10) * 0.32;
                if (offset.length() > maxOffset) offset.setLength(maxOffset);
                this.controls.target.copy(this.defaultTarget).add(offset);
            }
        }
    }

    applySelectionHighlight(oem, isHover = false) {
        const activeOem = oem || this.lockedOem;
        for (const part of this.partGroups) {
            let mode = null;
            if (activeOem && part.oem === activeOem) {
                mode = 'selected';
            } else if (oem === null && this.lockedOem === null && isHover && part.oem === this.hoverOem) {
                mode = 'hover';
            } else if (oem && part.oem === oem) {
                mode = 'hover';
            }
            for (const mesh of part.meshes) {
                if (!mesh.userData._mroOrigMat) {
                    mesh.userData._mroOrigMat = mesh.material;
                }
                if (mode === 'selected') {
                    if (!mesh.userData._mroSelMat) {
                        const base = mesh.userData._mroOrigMat;
                        const clone = base.clone();
                        if ('emissive' in clone) {
                            clone.emissive = new THREE.Color(0xf59e0b);
                            clone.emissiveIntensity = 0.32;
                        }
                        clone.needsUpdate = true;
                        mesh.userData._mroSelMat = clone;
                    }
                    mesh.material = mesh.userData._mroSelMat;
                } else if (mode === 'hover') {
                    if (!mesh.userData._mroHovMat) {
                        const base = mesh.userData._mroOrigMat;
                        const clone = base.clone();
                        if ('emissive' in clone) {
                            clone.emissive = new THREE.Color(0xfbbf24);
                            clone.emissiveIntensity = 0.24;
                        }
                        clone.needsUpdate = true;
                        mesh.userData._mroHovMat = clone;
                    }
                    mesh.material = mesh.userData._mroHovMat;
                } else {
                    mesh.material = mesh.userData._mroOrigMat;
                }
            }
            if (part.pinEl) {
                part.pinEl.classList.toggle('is-locked', this.lockedOem === part.oem);
                part.pinEl.classList.toggle('is-active', activeOem === part.oem);
            }
        }

        // BOM 行高亮同步
        this.rows.forEach((row) => {
            const rowOem = row.getAttribute('data-oem') || '';
            row.classList.toggle('is-active', !!activeOem && rowOem === activeOem);
        });
    }

    updatePreviewCard(oem, isLocked) {
        if (!this.previewEl) return;
        const targetOem = oem || this.lockedOem;
        if (!targetOem) {
            this.previewEl.innerHTML =
                '<strong>Hover or click a seal on the 3D model</strong>' +
                '<p class="mro-muted" style="margin:6px 0 0;">Rotate, zoom or slide Explode to separate the assembly. Click a seal or its OEM tag to lock the preview; click a BOM row to find it in 3D.</p>';
            return;
        }
        // 从 BOM 行读取已核验数据（不在前端编造任何参数）
        let row = null;
        for (const r of this.rows) {
            if ((r.getAttribute('data-oem') || '') === targetOem) { row = r; break; }
        }
        const name = row ? (row.getAttribute('data-name') || '') : '';
        const url = row ? (row.getAttribute('data-url') || '/parts/' + encodeURIComponent(targetOem)) : ('/parts/' + encodeURIComponent(targetOem));
        const rawPos = row ? String(row.getAttribute('data-pos') || '').trim() : '';
        const hasPos = rawPos !== '' && rawPos !== '—';
        const pos = hasPos ? rawPos : '';
        const partGroup = (this.partsByOem.get(targetOem) || [])[0];
        const rawKind = (row && row.getAttribute('data-kind')) || (partGroup ? partGroup.kind : '');
        const kindLabel = formatKindLabel(rawKind, name);
        const lockBadge = isLocked && this.lockedOem === targetOem ? ' <span class="mro-badge mro-badge--quote">LOCKED</span>' : '';
        const rfqHref = '/rfq?part=' + encodeURIComponent(targetOem) +
            '&model=' + encodeURIComponent(this.eqModel) +
            '&system=' + encodeURIComponent(this.systemLabel) +
            (hasPos ? '&position=' + encodeURIComponent(pos) : '');

        const metaText = hasPos
            ? 'Position: ' + pos + (kindLabel ? ' · ' + kindLabel : '')
            : (kindLabel ? 'Part Type: ' + kindLabel : 'OEM Part Number');
        const sysText = this.systemLabel ? '<div style="font-size:12px;color:#475569;margin-top:4px;">System: ' + escapeHtml(this.systemLabel) + '</div>' : '';

        this.previewEl.innerHTML =
            '<div style="font-size:12px;color:#64748b;display:flex;flex-wrap:wrap;align-items:center;gap:6px;">' +
            '<span>' + escapeHtml(metaText) + '</span>' + lockBadge + '</div>' +
            '<div class="mro-oem" style="font-size:20px;margin-top:6px;">' + escapeHtml(targetOem) + '</div>' +
            '<p class="mro-muted" style="margin:6px 0 0;font-size:13px;line-height:1.45;">' + escapeHtml(name) + '</p>' +
            sysText +
            '<div style="display:flex;flex-wrap:wrap;gap:8px;margin-top:12px;">' +
            '<a class="mro-btn mro-btn--secondary" style="padding:7px 11px;font-size:12px;white-space:nowrap;" href="' + escapeHtml(url) + '">Part Details</a>' +
            '<a class="mro-btn" style="padding:7px 11px;font-size:12px;white-space:nowrap;" href="' + escapeHtml(rfqHref) + '">RFQ This Part</a>' +
            '</div>';
    }

    findPartFromObject(obj) {
        if (this.meshToPart) {
            let cur = obj;
            while (cur) {
                if (cur.userData && cur.userData.mroOwnerPart) return cur.userData.mroOwnerPart;
                if (cur.isMesh && this.meshToPart.has(cur)) return this.meshToPart.get(cur);
                cur = cur.parent;
            }
        }
        let cur = obj;
        while (cur) {
            if (cur.userData && cur.userData.role === 'part' && cur.userData.oem) {
                const list = this.partsByOem.get(String(cur.userData.oem)) || [];
                return list.find((p) => p.node === cur) || list[0] || null;
            }
            cur = cur.parent;
        }
        return null;
    }

    pickAtPointer() {
        if (!this.modelRoot || !this.camera) return { part: null, isContext: false };
        this.raycaster.setFromCamera(this.pointerNdc, this.camera);
        const hits = this.raycaster.intersectObject(this.modelRoot, true);
        for (const hit of hits) {
            const part = this.findPartFromObject(hit.object);
            if (part) return { part, isContext: false };
            // 命中非零件网格时检查是否为结构参考壳体
            return { part: null, isContext: true };
        }
        return { part: null, isContext: false };
    }

    onPointerMove(ev) {
        if (!this.renderer || !this.camera) return;
        const rect = this.renderer.domElement.getBoundingClientRect();
        if (rect.width <= 0 || rect.height <= 0) return;
        this.pointerNdc.x = ((ev.clientX - rect.left) / rect.width) * 2 - 1;
        this.pointerNdc.y = -((ev.clientY - rect.top) / rect.height) * 2 + 1;
        this.pointerDirty = true;
    }

    onPointerUp(ev) {
        if (!this.pointerDownPos) return;
        const dx = ev.clientX - this.pointerDownPos.x;
        const dy = ev.clientY - this.pointerDownPos.y;
        this.pointerDownPos = null;
        if (Math.hypot(dx, dy) > 6) return; // 旋转拖拽不视为点击

        this.onPointerMove(ev);
        const picked = this.pickAtPointer();
        if (picked.part) {
            const next = this.lockedOem === picked.part.oem ? null : picked.part.oem;
            this.selectOem(next, false);
        } else {
            if (this.lockedOem !== null) {
                this.selectOem(null, false);
            } else if (picked.isContext && this.statusText) {
                this.setStatus('Structure housing / shaft is reference context (not a listed SKU). Click colored seals or O-rings.');
            }
        }
    }

    updateLeaderLines() {
        if (!this.leaderLines || !this.modelRoot) return;
        const arr = this.leaderLines.geometry.attributes.position.array;
        let idx = 0;
        const tmpA = new THREE.Vector3();
        const tmpB = new THREE.Vector3();
        for (const part of this.partGroups) {
            // 装配位置 = 当前世界位置 - group 自身爆炸位移（近似用根局部转换）
            part.node.getWorldPosition(tmpB);
            const u = part.node.userData || {};
            const ex = Array.isArray(u.explode) ? u.explode : [0, 0, 0];
            // 组当前世界矩阵的平移部分就是 exploded 后位置，原装配局部基准即 basePosition：
            // 直接从 explodables 找该组 base（局部），转换到父级当前矩阵
            let baseWorld = tmpB.clone();
            for (const it of this.explodables) {
                if (it.node === part.node) {
                    baseWorld.copy(it.base).addScaledVector(it.vec, 0);
                    if (part.node.parent) {
                        baseWorld.applyMatrix4(part.node.parent.matrixWorld);
                    }
                    break;
                }
            }
            tmpA.copy(part.localAnchor).applyMatrix4(part.node.matrixWorld);
            const start = baseWorld.clone().add(tmpA.clone().sub(tmpB));
            arr[idx++] = start.x; arr[idx++] = start.y; arr[idx++] = start.z;
            arr[idx++] = tmpA.x; arr[idx++] = tmpA.y; arr[idx++] = tmpA.z;
        }
        this.leaderLines.geometry.attributes.position.needsUpdate = true;
        this.leaderLines.visible = this.linesVisible && this.factor > 0.04;
    }

    updatePins() {
        if (!this.labelsHost || !this.camera) return;
        const w = this.stage.clientWidth || 800;
        const h = this.stage.clientHeight || 520;
        const v = new THREE.Vector3();
        const placed = [];
        // 先排已锁定/选中的标签，保证交互中的标签位置最优先不被推开
        const ordered = this.partGroups.slice().sort((a, b) => {
            const as = (this.lockedOem === a.oem || a.pinEl.classList.contains('is-active')) ? 0 : 1;
            const bs = (this.lockedOem === b.oem || b.pinEl.classList.contains('is-active')) ? 0 : 1;
            return as - bs;
        });
        for (const part of ordered) {
            if (!part.pinEl) continue;
            v.copy(part.localAnchor).applyMatrix4(part.node.matrixWorld).project(this.camera);
            const inFront = v.z < 1 && v.z > -1;
            if (!inFront) {
                part.pinEl.style.opacity = '0';
                part.pinEl.style.pointerEvents = 'none';
                continue;
            }
            let x = (v.x * 0.5 + 0.5) * w;
            let y = (-v.y * 0.5 + 0.5) * h - 20;
            const labelW = part.oem.length * 7.6 + 22;
            const labelH = 28;
            // 与已放置标签做矩形重叠分离（优先向上/下平移，减少视觉跳动）
            for (let iter = 0; iter < 24; iter++) {
                let moved = false;
                for (const p of placed) {
                    if (Math.abs(x - p.x) < (labelW + p.w) * 0.5 + 4 && Math.abs(y - p.y) < labelH) {
                        const push = labelH - Math.abs(y - p.y) + 2;
                        y += (y <= p.y ? -1 : 1) * push;
                        moved = true;
                    }
                }
                if (!moved) break;
            }
            x = Math.max(labelW * 0.5 + 4, Math.min(w - labelW * 0.5 - 4, x));
            y = Math.max(20, Math.min(h - 22, y));
            placed.push({ x, y, w: labelW });

            part.pinEl.style.left = x.toFixed(1) + 'px';
            part.pinEl.style.top = y.toFixed(1) + 'px';
            part.pinEl.style.opacity = '1';
            part.pinEl.style.pointerEvents = 'auto';
        }
    }

    setStatus(text) {
        if (this.statusText) this.statusText.textContent = text;
    }

    failGracefully(message, err) {
        this.error = err ? String(err.message || err) : message;
        this.loaded = false;
        this.root.dataset.mro3dState = 'fallback';
        this.root.dataset.mro3dLoaded = 'false';
        if (this.loadingOverlay) this.loadingOverlay.hidden = true;
        if (this.poster) this.poster.classList.remove('is-hidden');
        this.setStatus(message);
        const notice = this.root.querySelector('[data-mro-3d-fallback-note]');
        if (notice) {
            notice.hidden = false;
            notice.textContent = message;
        }
    }

    resize() {
        if (!this.renderer || !this.camera || !this.stage) return;
        const w = Math.max(300, this.stage.clientWidth || 800);
        const h = Math.max(300, this.stage.clientHeight || 520);
        this.camera.aspect = w / h;
        this.camera.updateProjectionMatrix();
        this.renderer.setSize(w, h, false);
        this.updatePins();
    }

    startLoop() {
        const tick = () => {
            if (this.disposed) return;
            requestAnimationFrame(tick);
            if (document.hidden) return;

            const now = performance.now();
            if (this.anim) {
                const t = Math.min(1, (now - this.anim.start) / this.anim.duration);
                const eased = easeInOutCubic(t);
                this.setExplode(this.anim.from + (this.anim.to - this.anim.from) * eased);
                if (t >= 1) this.stopAnimation();
            }

            this.controls.update();

            if (this.pointerDirty && this.lockedOem === null) {
                this.pointerDirty = false;
                const picked = this.pickAtPointer();
                this.renderer.domElement.style.cursor = picked.part ? 'pointer' : 'grab';
                this.hoverOem = picked.part ? picked.part.oem : null;
                this.applySelectionHighlight(this.hoverOem, true);
                if (picked.part) {
                    this.updatePreviewCard(picked.part.oem, false);
                } else {
                    this.updatePreviewCard(null, false);
                }
            }

            this.updateSelectionHelper();
            this.renderer.render(this.scene, this.camera);
            this.updatePins();
            this._frameCount = (this._frameCount || 0) + 1;
        };
        requestAnimationFrame(tick);
    }

    getState() {
        return {
            loaded: this.loaded,
            error: this.error,
            state: this.root.dataset.mro3dState || 'init',
            factor: Number(this.factor.toFixed(4)),
            lockedOem: this.lockedOem,
            partGroupCount: this.partGroups.length,
            oems: Array.from(this.partsByOem.keys()),
            bomCount: this.bomCount,
            explodableNodeCount: this.explodables.length,
            framesRendered: this._frameCount || 0,
            drawCalls: this.renderer ? this.renderer.info.render.calls : 0,
            triangles: this.renderer ? this.renderer.info.render.triangles : 0,
            programs: this.renderer && this.renderer.info.programs ? this.renderer.info.programs.length : 0,
            modelUrl: this.modelUrl,
        };
    }

    projectPartToScreen(oem) {
        const list = this.partsByOem.get(String(oem)) || [];
        if (!list.length || !this.camera || !this.stage) return null;
        const v = new THREE.Vector3();
        v.copy(list[0].localAnchor).applyMatrix4(list[0].node.matrixWorld).project(this.camera);
        const rect = this.renderer.domElement.getBoundingClientRect();
        return {
            x: rect.left + (v.x * 0.5 + 0.5) * rect.width,
            y: rect.top + (-v.y * 0.5 + 0.5) * rect.height,
            ndc: { x: v.x, y: v.y, z: v.z },
        };
    }
}

function boot() {
    const roots = Array.from(document.querySelectorAll('[data-mro-3d-viewer]'));
    const jobs = [];
    for (const root of roots) {
        if (registry.byRoot.has(root)) {
            jobs.push(registry.byRoot.get(root).startPromise);
            continue;
        }
        const inst = new MroExplodedViewer(root);
        registry.instances.push(inst);
        registry.byRoot.set(root, inst);
        inst.startPromise = inst.start();
        jobs.push(inst.startPromise);
    }
    return Promise.all(jobs);
}

registry.mount = (root) => {
    if (!root) return boot();
    if (registry.byRoot.has(root)) return registry.byRoot.get(root).startPromise;
    const inst = new MroExplodedViewer(root);
    registry.instances.push(inst);
    registry.byRoot.set(root, inst);
    inst.startPromise = inst.start();
    return inst.startPromise;
};

window.WelineMro3D = registry;
registry.ready = document.readyState === 'loading'
    ? new Promise((resolve) => document.addEventListener('DOMContentLoaded', () => resolve(boot()), { once: true }))
    : boot();
