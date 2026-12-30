"""
Weline_MroParts — Blender 参数化工业密封件爆炸图建模与压缩 glTF 导出器。

运行方式（本机 Blender 4.2 LTS 无头模式）：
  Blender --background --factory-startup --python build_exploded_models.py -- \
      <specs_json_path> <output_glb_dir> [--render-dir <preview_png_dir>]

每个设备系统组合（<eq_slug>__<system_slug>）生成一个独立 .glb：
  - Draco 网格压缩（KHR_draco_mesh_compression, level 7）
  - 可点击 OEM 零件组带 extras: role="part", oem, part_number, label, kind, position_no, qty, explode=[dx,dy,dz]
  - 壳体/轴/齿轮等结构参考件带 extras: role="context", label, explode=[dx,dy,dz]
  - 所有网格变换干净（rotation=0, scale=1，顶点已归一化到局部原点）
"""

import bpy
import bmesh
import json
import math
import os
import sys
from mathutils import Vector, Matrix


# ---------------------------------------------------------------------------
# 基础工具：场景与材质
# ---------------------------------------------------------------------------

def clear_scene():
    bpy.ops.object.select_all(action='SELECT')
    bpy.ops.object.delete(use_global=False)
    for datablocks in (bpy.data.meshes, bpy.data.curves, bpy.data.materials, bpy.data.cameras, bpy.data.lights):
        # 仅清理孤儿数据
        for block in list(datablocks):
            if block.users == 0:
                datablocks.remove(block)


def make_mat(name, rgba, metallic=0.0, roughness=0.45):
    mat = bpy.data.materials.new(name)
    mat.use_nodes = True
    bsdf = mat.node_tree.nodes.get('Principled BSDF')
    if bsdf:
        bsdf.inputs['Base Color'].default_value = rgba
        bsdf.inputs['Metallic'].default_value = metallic
        bsdf.inputs['Roughness'].default_value = roughness
    mat.diffuse_color = rgba
    return mat


def build_materials():
    return {
        'cast': make_mat('CastIron', (0.19, 0.21, 0.23, 1.0), metallic=0.65, roughness=0.42),
        'cast_light': make_mat('CastAluminum', (0.56, 0.58, 0.60, 1.0), metallic=0.8, roughness=0.34),
        'steel': make_mat('MachinedSteel', (0.68, 0.70, 0.73, 1.0), metallic=0.92, roughness=0.22),
        'chrome': make_mat('ChromeRod', (0.88, 0.90, 0.93, 1.0), metallic=1.0, roughness=0.08),
        'dark_steel': make_mat('DarkSteel', (0.30, 0.32, 0.35, 1.0), metallic=0.85, roughness=0.3),
        'brass': make_mat('BrassFitting', (0.76, 0.56, 0.24, 1.0), metallic=0.9, roughness=0.24),
        'green_paint': make_mat('BrandAccentGreen', (0.14, 0.36, 0.16, 1.0), metallic=0.25, roughness=0.42),
        'red_paint': make_mat('BrandAccentRed', (0.58, 0.12, 0.10, 1.0), metallic=0.25, roughness=0.42),
        'nbr': make_mat('NBR_BlackRubber', (0.035, 0.038, 0.044, 1.0), metallic=0.0, roughness=0.28),
        'hnbr': make_mat('HNBR_GreenBlack', (0.11, 0.19, 0.13, 1.0), metallic=0.0, roughness=0.3),
        'viton': make_mat('FKM_Brown', (0.26, 0.11, 0.07, 1.0), metallic=0.0, roughness=0.34),
        'ptfe': make_mat('PTFE_Ivory', (0.94, 0.93, 0.88, 1.0), metallic=0.0, roughness=0.26),
        'pu_blue': make_mat('PU_BlueUrethane', (0.10, 0.42, 0.74, 1.0), metallic=0.0, roughness=0.3),
        'pu_amber': make_mat('PU_AmberUrethane', (0.88, 0.55, 0.14, 1.0), metallic=0.0, roughness=0.32),
        'filled_ptfe': make_mat('FilledPTFE_Teal', (0.18, 0.40, 0.46, 1.0), metallic=0.05, roughness=0.28),
        'foam': make_mat('FoamGasket_Charcoal', (0.22, 0.24, 0.27, 1.0), metallic=0.0, roughness=0.92),
        'fibre': make_mat('FibreGasket_Tan', (0.68, 0.53, 0.32, 1.0), metallic=0.0, roughness=0.85),
        'copper': make_mat('CopperWasher', (0.82, 0.45, 0.25, 1.0), metallic=0.9, roughness=0.25),
    }


# ---------------------------------------------------------------------------
# 网格基础构造（全部局部坐标、X 轴为回转主轴）
# ---------------------------------------------------------------------------

def mesh_from_bmesh(name, bm, mat=None, smooth=False, bevel=0.0):
    bmesh.ops.recalc_face_normals(bm, faces=list(bm.faces))
    me = bpy.data.meshes.new(name)
    bm.to_mesh(me)
    bm.free()
    me.update()
    obj = bpy.data.objects.new(name, me)
    bpy.context.scene.collection.objects.link(obj)
    if mat is not None:
        obj.data.materials.append(mat)
    for poly in me.polygons:
        poly.use_smooth = bool(smooth)
    if bevel > 0.0:
        mod = obj.modifiers.new('EdgeBevel', 'BEVEL')
        mod.width = bevel
        mod.segments = 2
        mod.limit_method = 'ANGLE'
        mod.angle_limit = math.radians(32)
        mod.use_clamp_overlap = True
        apply_modifier(obj, mod)
    return obj


def apply_modifier(obj, mod):
    bpy.context.view_layer.objects.active = obj
    for o in bpy.context.selected_objects:
        o.select_set(False)
    obj.select_set(True)
    bpy.ops.object.modifier_apply(modifier=mod.name)
    obj.select_set(False)


def lathe_obj(name, profile_xr, mat, segments=64, arc=360.0, start_deg=0.0, bevel=0.0, smooth=True, parent=None, loc=(0, 0, 0)):
    """绕 X 轴回转截面 [(x, r), ...]（闭截面多边形）生成实体/壳体；arc<360 时生成开口剖切壳并封端面。"""
    bm = bmesh.new()
    full = arc >= 359.999
    rings = segments if full else segments + 1
    grid = []
    for j in range(rings):
        theta = math.radians(start_deg + (arc * j) / segments)
        c, s = math.cos(theta), math.sin(theta)
        ring_verts = []
        for (x, r) in profile_xr:
            ring_verts.append(bm.verts.new((x, r * c, r * s)))
        grid.append(ring_verts)
    np = len(profile_xr)
    nstep = segments
    for j in range(nstep):
        jn = (j + 1) % rings
        for i in range(np):
            inext = (i + 1) % np
            v1 = grid[j][i]
            v2 = grid[jn][i]
            v3 = grid[jn][inext]
            v4 = grid[j][inext]
            if len({v1, v2, v3, v4}) >= 3:
                try:
                    bm.faces.new([v1, v2, v3, v4])
                except ValueError:
                    pass
    if not full:
        bm.faces.new(list(grid[0]))
        bm.faces.new(list(grid[-1]))
    obj = mesh_from_bmesh(name, bm, mat=mat, smooth=smooth, bevel=bevel)
    obj.location = loc
    if parent is not None:
        obj.parent = parent
    return obj


def ring_obj(name, ir, or_, w, mat, bevel=None, arc=360.0, start_deg=0.0, segments=64, parent=None, loc=(0, 0, 0)):
    if ir <= 1e-4 and arc >= 359.999:
        # 实心圆盘直接用锥柱体网格，避免轴心退化面
        bm = bmesh.new()
        bmesh.ops.create_cone(bm, cap_ends=True, cap_tris=False, segments=max(12, segments), radius1=or_, radius2=or_, depth=w)
        rotate_matrix = Matrix.Rotation(math.pi / 2.0, 3, 'Y')
        bmesh.ops.rotate(bm, verts=list(bm.verts), cent=(0, 0, 0), matrix=rotate_matrix)
        obj = mesh_from_bmesh(name, bm, mat=mat, smooth=True, bevel=(min(w * 0.15, 0.03) if bevel is None else bevel))
        obj.location = loc
        if parent is not None:
            obj.parent = parent
        return obj
    hw = w / 2.0
    b = (min(hw * 0.35, (or_ - ir) * 0.28) if bevel is None else bevel)
    b = max(0.0, min(b, (or_ - ir) * 0.45, hw * 0.45))
    if b <= 1e-5:
        prof = [(-hw, ir), (hw, ir), (hw, or_), (-hw, or_)]
    else:
        prof = [
            (-hw + b, ir), (hw - b, ir), (hw, ir + b), (hw, or_ - b),
            (hw - b, or_), (-hw + b, or_), (-hw, or_ - b), (-hw, ir + b),
        ]
    return lathe_obj(name, prof, mat, segments=segments, arc=arc, start_deg=start_deg, smooth=True, parent=parent, loc=loc)


def lip_seal_obj(name, ir, or_, w, mat, metal_case_mat=None, parent=None, loc=(0, 0, 0)):
    """径向轴唇形油封（L 形主密封唇 + 金属外骨架加强环）。"""
    hw = w / 2.0
    th = (or_ - ir) * 0.26
    prof = [
        (-hw, ir), (hw * 0.55, ir), (hw, ir + th * 1.15),
        (hw, or_), (-hw, or_),
    ]
    parts = [lathe_obj(name + '_Rubber', prof, mat, segments=64, smooth=True, parent=parent, loc=loc)]
    if metal_case_mat is not None:
        case_loc = (loc[0] - w * 0.08, loc[1], loc[2])
        parts.append(ring_obj(name + '_Case', or_ - th * 0.5, or_ + 0.004, w * 0.8, metal_case_mat,
                              bevel=0.004, parent=parent, loc=case_loc))
    return parts[0]


def ucup_obj(name, ir, or_, w, mat, parent=None, loc=(0, 0, 0), open_dir=1):
    """U 型液压密封圈 / 防尘圈截面（双唇朝 +X 或 -X 方向张开，严格非自交 8 点多边形）。"""
    hw = w / 2.0
    span = or_ - ir
    t = span * 0.22
    heel = w * 0.38
    if open_dir >= 0:
        prof = [
            (-hw, ir), (hw, ir), (hw, ir + t), (-hw + heel, ir + t),
            (-hw + heel, or_ - t), (hw, or_ - t), (hw, or_), (-hw, or_),
        ]
    else:
        prof = [
            (hw, ir), (-hw, ir), (-hw, ir + t), (hw - heel, ir + t),
            (hw - heel, or_ - t), (-hw, or_ - t), (-hw, or_), (hw, or_),
        ]
    return lathe_obj(name, prof, mat, segments=64, smooth=True, parent=parent, loc=loc)


def torus_obj(name, major_r, minor_r, mat, major_seg=72, minor_seg=20, parent=None, loc=(0, 0, 0), arc=360.0):
    bm = bmesh.new()
    full = arc >= 359.999
    rings = major_seg if full else major_seg + 1
    grid = []
    for j in range(rings):
        theta = math.radians((arc * j) / major_seg)
        ct, st = math.cos(theta), math.sin(theta)
        row = []
        for i in range(minor_seg):
            phi = 2.0 * math.pi * i / minor_seg
            cp, sp = math.cos(phi), math.sin(phi)
            r = major_r + minor_r * cp
            x = minor_r * sp
            row.append(bm.verts.new((x, r * ct, r * st)))
        grid.append(row)
    for j in range(major_seg):
        jn = (j + 1) % rings
        for i in range(minor_seg):
            inext = (i + 1) % minor_seg
            try:
                bm.faces.new([grid[j][i], grid[jn][i], grid[jn][inext], grid[j][inext]])
            except ValueError:
                pass
    if not full:
        bm.faces.new(list(grid[0]))
        bm.faces.new(list(grid[-1]))
    obj = mesh_from_bmesh(name, bm, mat=mat, smooth=True)
    obj.location = loc
    if parent is not None:
        obj.parent = parent
    return obj


def quad_ring_obj(name, major_r, minor_r, mat, parent=None, loc=(0, 0, 0)):
    """X 形四唇密封圈（Quad Ring）：四叶瓣截面。"""
    bm = bmesh.new()
    major_seg, minor_seg = 72, 32
    grid = []
    for j in range(major_seg):
        theta = 2.0 * math.pi * j / major_seg
        ct, st = math.cos(theta), math.sin(theta)
        row = []
        for i in range(minor_seg):
            phi = 2.0 * math.pi * i / minor_seg
            lobe = minor_r * (0.82 + 0.22 * math.cos(4.0 * phi))
            r = major_r + lobe * math.cos(phi)
            x = lobe * math.sin(phi)
            row.append(bm.verts.new((x, r * ct, r * st)))
        grid.append(row)
    for j in range(major_seg):
        jn = (j + 1) % major_seg
        for i in range(minor_seg):
            inext = (i + 1) % minor_seg
            bm.faces.new([grid[j][i], grid[jn][i], grid[jn][inext], grid[j][inext]])
    obj = mesh_from_bmesh(name, bm, mat=mat, smooth=True)
    obj.location = loc
    if parent is not None:
        obj.parent = parent
    return obj


def cyl_obj(name, r, length, mat, segments=64, ir=0.0, bevel=0.0, parent=None, loc=(0, 0, 0)):
    if ir > 0.0:
        return ring_obj(name, ir, r, length, mat, bevel=bevel, segments=segments, parent=parent, loc=loc)
    return lathe_obj(name, [(-length / 2.0, 0.0001), (length / 2.0, 0.0001), (length / 2.0, r), (-length / 2.0, r)],
                     mat, segments=segments, smooth=True, bevel=bevel, parent=parent, loc=loc)


def hex_nut_obj(name, outer_r, ir, w, mat, parent=None, loc=(0, 0, 0)):
    """六角螺母 / 六角接头体（外六角、圆内孔、带端面倒角环）。"""
    bm = bmesh.new()
    # 外六角 6 边形 + 内圆孔 36 边形：用内外圈各 36 点（外圈 6 角插值半径）做规整环形网格
    seg = 36
    rows = []
    for x in (-w / 2.0, w / 2.0):
        outer_row = []
        inner_row = []
        for i in range(seg):
            theta = 2.0 * math.pi * i / seg
            # 正六边形半径公式：r(theta) = R*cos(pi/6)/cos((theta % pi/3) - pi/6)
            sector = (theta % (math.pi / 3.0)) - (math.pi / 6.0)
            rr = outer_r * math.cos(math.pi / 6.0) / max(0.3, math.cos(sector))
            outer_row.append(bm.verts.new((x, rr * math.cos(theta), rr * math.sin(theta))))
            inner_row.append(bm.verts.new((x, ir * math.cos(theta), ir * math.sin(theta))))
        rows.append((outer_row, inner_row))
    (o0, i0), (o1, i1) = rows
    for i in range(seg):
        n = (i + 1) % seg
        bm.faces.new([o0[i], o0[n], o1[n], o1[i]])
        bm.faces.new([i0[n], i0[i], i1[i], i1[n]])
        bm.faces.new([o0[n], o0[i], i0[i], i0[n]])
        bm.faces.new([o1[i], o1[n], i1[n], i1[i]])
    obj = mesh_from_bmesh(name, bm, mat=mat, smooth=False, bevel=0.012)
    obj.location = loc
    if parent is not None:
        obj.parent = parent
    return obj


def rotate_mesh_data(obj, matrix):
    obj.data.transform(matrix)
    bm = bmesh.new()
    bm.from_mesh(obj.data)
    bmesh.ops.recalc_face_normals(bm, faces=list(bm.faces))
    bm.to_mesh(obj.data)
    bm.free()
    obj.data.update()


def curve_plate_x(name, outer_uv, holes_uv, thickness, mat, parent=None, loc=(0, 0, 0), bevel=0.0, axis='X'):
    """带孔多边形薄板拉伸。axis='X' 时外轮廓定义在 YZ 平面沿 X 拉伸；axis='Z' 时在 XY 平面沿 Z 拉伸。"""
    cu = bpy.data.curves.new(name + '_Curve', type='CURVE')
    cu.dimensions = '2D'
    cu.resolution_u = 2
    cu.fill_mode = 'BOTH'
    cu.extrude = thickness / 2.0
    if bevel > 0.0:
        cu.bevel_depth = bevel
        cu.bevel_resolution = 1

    def add_spline(pts):
        sp = cu.splines.new('POLY')
        sp.points.add(len(pts) - 1)
        for idx, (pu, pv) in enumerate(pts):
            sp.points[idx].co = (pu, pv, 0.0, 1.0)
        sp.use_cyclic_u = True

    add_spline(outer_uv)
    for hole in holes_uv:
        add_spline(hole)

    obj = bpy.data.objects.new(name, cu)
    bpy.context.scene.collection.objects.link(obj)
    if mat is not None:
        obj.data.materials.append(mat)
    bpy.context.view_layer.objects.active = obj
    for o in bpy.context.selected_objects:
        o.select_set(False)
    obj.select_set(True)
    bpy.ops.object.convert(target='MESH')
    obj = bpy.context.view_layer.objects.active
    if axis == 'X':
        # world_x = local_z(厚度), world_y = local_y, world_z = local_x
        m = Matrix(((0, 0, 1, 0), (0, 1, 0, 0), (1, 0, 0, 0), (0, 0, 0, 1)))
        obj.data.transform(m)
    for p in obj.data.polygons:
        p.use_smooth = False
    bm = bmesh.new()
    bm.from_mesh(obj.data)
    bmesh.ops.recalc_face_normals(bm, faces=list(bm.faces))
    bm.to_mesh(obj.data)
    bm.free()
    obj.data.update()
    obj.select_set(False)
    obj.location = loc
    if parent is not None:
        obj.parent = parent
    return obj


def sphere_obj(name, r, mat, parent=None, loc=(0, 0, 0), u=24, v=16):
    bm = bmesh.new()
    bmesh.ops.create_uvsphere(bm, u_segments=u, v_segments=v, radius=r)
    obj = mesh_from_bmesh(name, bm, mat=mat, smooth=True)
    obj.location = loc
    if parent is not None:
        obj.parent = parent
    return obj


def box_bevel_obj(name, sx, sy, sz, mat, parent=None, loc=(0, 0, 0), bevel=0.05):
    bm = bmesh.new()
    bmesh.ops.create_cube(bm, size=1.0)
    for v in bm.verts:
        v.co.x *= sx
        v.co.y *= sy
        v.co.z *= sz
    obj = mesh_from_bmesh(name, bm, mat=mat, smooth=False, bevel=bevel)
    obj.location = loc
    if parent is not None:
        obj.parent = parent
    return obj


def orient_z(obj):
    """把局部 X 轴几何旋转为局部 Z 轴朝上（用于竖直油口/螺栓/立柱）。"""
    rotate_mesh_data(obj, Matrix.Rotation(-math.pi / 2.0, 4, 'Y'))
    return obj


def circle_pts(cx, cy, r, n=28, reverse=False):
    out = []
    for i in range(n):
        t = 2.0 * math.pi * i / n
        if reverse:
            t = -t
        out.append((cx + r * math.cos(t), cy + r * math.sin(t)))
    return out


def rounded_rect_pts(w, h, r, steps=6):
    pts = []
    corners = [
        (w / 2 - r, h / 2 - r, 0.0),
        (-w / 2 + r, h / 2 - r, math.pi / 2),
        (-w / 2 + r, -h / 2 + r, math.pi),
        (w / 2 - r, -h / 2 + r, 1.5 * math.pi),
    ]
    for (cx, cy, a0) in corners:
        for s in range(steps + 1):
            a = a0 + (math.pi / 2.0) * (s / steps)
            pts.append((cx + r * math.cos(a), cy + r * math.sin(a)))
    return pts


def spring_obj(name, radius, wire_r, length, coils, mat, parent=None, loc=(0, 0, 0)):
    cu = bpy.data.curves.new(name + '_Curve', type='CURVE')
    cu.dimensions = '3D'
    cu.bevel_depth = wire_r
    cu.bevel_resolution = 3
    sp = cu.splines.new('POLY')
    n = int(coils * 28)
    sp.points.add(n)
    for i in range(n + 1):
        t = i / n
        ang = t * coils * 2.0 * math.pi
        x = -length / 2.0 + t * length
        sp.points[i].co = (x, radius * math.cos(ang), radius * math.sin(ang), 1.0)
    obj = bpy.data.objects.new(name, cu)
    bpy.context.scene.collection.objects.link(obj)
    if mat is not None:
        obj.data.materials.append(mat)
    bpy.context.view_layer.objects.active = obj
    for o in bpy.context.selected_objects:
        o.select_set(False)
    obj.select_set(True)
    bpy.ops.object.convert(target='MESH')
    obj = bpy.context.view_layer.objects.active
    obj.select_set(False)
    for p in obj.data.polygons:
        p.use_smooth = True
    obj.location = loc
    if parent is not None:
        obj.parent = parent
    return obj


def gear_obj(name, teeth, outer_r, root_r, bore_r, w, mat, parent=None, loc=(0, 0, 0)):
    outer = []
    step = 2.0 * math.pi / teeth
    for t in range(teeth):
        base = t * step
        pts = [
            (base + 0.00 * step, root_r),
            (base + 0.18 * step, root_r),
            (base + 0.32 * step, outer_r),
            (base + 0.58 * step, outer_r),
            (base + 0.72 * step, root_r),
        ]
        for (a, r) in pts:
            outer.append((r * math.cos(a), r * math.sin(a)))
    hole = circle_pts(0, 0, bore_r, n=36)
    return curve_plate_x(name, outer, [hole], w, mat, parent=parent, loc=loc)


def splined_shaft_obj(name, r_shaft, spline_outer_r, length, spline_len, mat, loc=(0, 0, 0), parent=None, splines=12):
    """在单一 bmesh 中生成圆柱轴芯 + 外伸花键齿条（无 join 调用，拓扑干净）。"""
    bm = bmesh.new()
    bmesh.ops.create_cone(bm, cap_ends=True, cap_tris=False, segments=48, radius1=r_shaft, radius2=r_shaft, depth=length)
    bmesh.ops.rotate(bm, verts=list(bm.verts), cent=(0, 0, 0), matrix=Matrix.Rotation(math.pi / 2.0, 3, 'Y'))

    tooth_h = spline_outer_r - r_shaft
    # 花键只布置在轴外伸段（局部 X 正半轴末端，长度 spline_len）
    x_mid = length / 2.0 - spline_len / 2.0 - 0.05
    x0, x1 = x_mid - spline_len / 2.0, x_mid + spline_len / 2.0
    half_w = r_shaft * 0.14
    r_in = r_shaft - tooth_h * 0.25
    r_out = spline_outer_r
    for k in range(splines):
        ang = 2.0 * math.pi * k / splines
        c, s = math.cos(ang), math.sin(ang)
        # 径向单位向量 (0, c, s)，切向单位向量 (0, -s, c)
        pts8 = [
            (x0, -half_w, r_in), (x1, -half_w, r_in), (x1, half_w, r_in), (x0, half_w, r_in),
            (x0, -half_w, r_out), (x1, -half_w, r_out), (x1, half_w, r_out), (x0, half_w, r_out),
        ]
        bverts = []
        for (px, pt, pr) in pts8:
            wy = pr * c - pt * s
            wz = pr * s + pt * c
            bverts.append(bm.verts.new((px, wy, wz)))
        for f in [(0, 3, 2, 1), (4, 5, 6, 7), (0, 1, 5, 4), (1, 2, 6, 5), (2, 3, 7, 6), (3, 0, 4, 7)]:
            bm.faces.new([bverts[i] for i in f])

    obj = mesh_from_bmesh(name, bm, mat=mat, smooth=True)
    obj.location = loc
    if parent is not None:
        obj.parent = parent
    return obj


def make_group(name, role, explode, oem=None, label='', kind='', pos='', qty=0, parent=None, loc=(0, 0, 0)):
    empty = bpy.data.objects.new(name, None)
    empty.empty_display_type = 'PLAIN_AXES'
    empty.empty_display_size = 0.3
    bpy.context.scene.collection.objects.link(empty)
    empty.location = loc
    if parent is not None:
        empty.parent = parent
    empty['role'] = role
    # glTF export_yup=True 会把节点 translation 从 Blender (x,y,z) 映射为 (x,z,-y)；
    # extras 内的自定义向量不会被自动转换，必须按同一映射显式转成 glTF Y-up 空间向量。
    ex_x, ex_z, ex_neg_y = float(explode[0]), float(explode[2]), -float(explode[1])
    empty['explode'] = [round(ex_x, 4), round(ex_z, 4), round(ex_neg_y, 4)]
    if oem:
        s = str(oem)
        empty['oem'] = s
        empty['part_number'] = s
    empty['label'] = str(label)
    if kind:
        empty['kind'] = str(kind)
    if pos:
        empty['position_no'] = str(pos)
    if qty:
        empty['qty'] = int(qty)
    return empty


def short_label(name, maxlen=44):
    s = (name or '').split('(')[0].split('—')[0].strip()
    return s if len(s) <= maxlen else (s[:maxlen - 1].rstrip() + '…')


# ---------------------------------------------------------------------------
# 密封件通用几何构造器（按 part_kind 生成逼真的密封件几何）
# ---------------------------------------------------------------------------

def build_o_ring(parent, mats, major_r, cs, mat_key='nbr', loc=(0, 0, 0), name='ORing'):
    return [torus_obj(name, major_r, cs, mats[mat_key], parent=parent, loc=loc)]


def create_sub(grp, loc, explode):
    sub = make_group('Sub', 'sub', explode, parent=grp, loc=loc)
    return sub


def build_kit_contents(grp, mats, oem, variant_idx=0, kind='seal_kit', scale=1.0, spread=1.0):
    s = scale
    accent = ['nbr', 'hnbr', 'viton'][variant_idx % 3]

    if kind in ('gasket_set',):
        # 垫片组：多片不同外形的纸基/金属包边垫片 + O 圈
        for i, (rad, th, ang) in enumerate([(0.78, 0.035, 0), (0.58, 0.035, 30), (0.42, 0.035, 65)]):
            sub = create_sub(grp, (i * 0.16 - 0.16, 0.0, 0.0), (i * 0.9 - 0.9, 0.0, 0.0))
            pts = rounded_rect_pts(rad * 2.1, rad * 1.7, rad * 0.35, steps=5)
            inner = rounded_rect_pts(rad * 1.5, rad * 1.1, rad * 0.25, steps=5)
            holes = [inner] + [circle_pts(px, py, 0.055, n=16) for (px, py) in [(rad*0.9, 0), (-rad*0.9, 0), (0, rad*0.68), (0, -rad*0.68)]]
            curve_plate_x('Gasket%d' % i, pts, holes, th, mats['fibre'], parent=sub)
        sub = create_sub(grp, (0.3, 0.0, 0.0), (1.4, 0.0, 0.4))
        torus_obj('GK_O', 0.26 * s, 0.045 * s, mats['nbr'], parent=sub)
        return

    if kind in ('foam_gasket',):
        # 泡沫壳体垫：厚泡棉异形垫
        pts = rounded_rect_pts(2.3 * s, 1.85 * s, 0.35, steps=6)
        inner = rounded_rect_pts(1.55 * s, 1.1 * s, 0.24, steps=5)
        holes = [inner] + [circle_pts(px, py, 0.08, n=16) for (px, py) in [(0.98*s, 0.72*s), (-0.98*s, 0.72*s), (0.98*s, -0.72*s), (-0.98*s, -0.72*s)]]
        curve_plate_x('FoamGasket', pts, holes, 0.12, mats['foam'], parent=grp, bevel=0.01)
        # 附带两条小密封圈
        sub = create_sub(grp, (0.0, 0.85, 0.0), (0.0, 0.7, 0.0))
        torus_obj('FoamOR', 0.18, 0.038, mats['nbr'], parent=sub)
        return

    # 套件（seal_kit）：7–8 个不同规格与截面的密封件组合，全部可二次扇开
    entries = [
        # (loc, explode, type_tag, args)
        ((0, 0, 0), (0.0, 0.0, 0.0), 'quad', (0.32 * s, 0.058 * s, mats[accent])),
        ((-0.14, 0.50, 0.22), (-0.55, 0.50, 0.25), 'o', (0.22 * s, 0.045 * s, mats['nbr'])),
        ((-0.10, -0.48, 0.24), (-0.50, -0.50, 0.25), 'b', (0.18 * s, 0.27 * s, 0.05 * s, mats['ptfe'])),
        ((-0.10, 0.42, -0.34), (-0.45, 0.40, -0.48), 'o', (0.16 * s, 0.038 * s, mats['hnbr'])),
        ((0.08, -0.38, -0.34), (-0.30, -0.38, -0.48), 'q2', (0.16 * s, 0.042 * s, mats['nbr'])),
        ((0.18, 0.0, 0.64), (0.45, 0.0, 0.58), 'u', (0.19 * s, 0.32 * s, 0.20 * s, mats['pu_blue'])),
        ((0.24, 0.0, -0.64), (0.55, 0.0, -0.58), 'o', (0.18 * s, 0.04 * s, mats['viton'])),
        ((0.34, 0.60, -0.06), (0.75, 0.50, -0.05), 'b', (0.13 * s, 0.20 * s, 0.042 * s, mats['ptfe'])),
    ]
    for idx, (loc, ex, tag, args) in enumerate(entries):
        loc_scaled = (loc[0] * min(spread, 1.4), loc[1] * spread, loc[2] * spread)
        sub = create_sub(grp, loc_scaled, ex)
        if tag == 'o':
            torus_obj('K_O%d' % idx, args[0], args[1], args[2], parent=sub)
        elif tag == 'quad':
            quad_ring_obj('K_Q%d' % idx, args[0], args[1], args[2], parent=sub)
        elif tag == 'q2':
            quad_ring_obj('K_Q2_%d' % idx, args[0], args[1], args[2], parent=sub)
        elif tag == 'b':
            ring_obj('K_B%d' % idx, args[0], args[1], args[2], args[3], bevel=0.006, parent=sub)
        elif tag == 'u':
            ucup_obj('K_U%d' % idx, args[0], args[1], args[2], args[3], parent=sub)


# ---------------------------------------------------------------------------
# 扇出排布数学工具
# ---------------------------------------------------------------------------

def fan_ring_targets(n, radius, x_planes=3, x_step=2.0, y_center=0.0, z_center=0.0, start_deg=90.0):
    """围绕 X 轴均匀扇出到圆周并错层 X，避免任何两件在完全爆炸时重叠。"""
    out = []
    planes = max(1, x_planes)
    for i in range(max(1, n)):
        theta = math.radians(start_deg + (360.0 * i) / max(1, n))
        plane = (i % planes) - (planes - 1) / 2.0
        x = plane * x_step
        y = y_center + radius * math.cos(theta)
        z = z_center + radius * math.sin(theta)
        out.append((x, y, z))
    return out


def place_sub_world(grp, grp_base, grp_exp, a_world, e_world, explode=None):
    """
    在父组 grp 下创建子组，使其装配位世界坐标恰为 a_world、全爆炸世界坐标恰为 e_world。
    若给 explode 则优先使用显式相对扇出向量。
    """
    local = (a_world[0] - grp_base[0], a_world[1] - grp_base[1], a_world[2] - grp_base[2])
    if explode is None:
        ex = (e_world[0] - grp_exp[0] - local[0], e_world[1] - grp_exp[1] - local[1], e_world[2] - grp_exp[2] - local[2])
    else:
        ex = explode
    return create_sub(grp, local, ex), local


def radial_ring_world_targets(n, center, base_radius, ring_r, fan_center, fan_radius):
    """为同一 OEM 下的 N 个圈生成装配位置（绕圆周分布）与爆炸位置（整齐扇形）。"""
    a_list, e_list = [], []
    n = max(1, n)
    for j in range(n):
        ang = 2.0 * math.pi * j / n
        a_list.append((center[0], center[1] + base_radius * math.cos(ang), center[2] + base_radius * math.sin(ang)))
        # 爆炸位置：围绕 fan_center 错层排布
        fx = fan_center[0] + (j - (n - 1) / 2.0) * 0.55
        fy = fan_center[1] + ring_r * math.cos(ang * 0.5)
        fz = fan_center[2] + ring_r * math.sin(ang * 0.5)
        e_list.append((fx, fy, fz))
    return a_list, e_list


# ---------------------------------------------------------------------------
# 总成一：液压齿轮泵（John Deere 4440/4455 & Case IH MCV 泵 / 早期转向泵）
# ---------------------------------------------------------------------------

def build_pump_assembly(root, mats, spec, accent_key):
    usages = spec['usages']
    n = len(usages)
    fan_targets = fan_ring_targets(n, radius=5.6, x_planes=3, x_step=2.6, start_deg=90.0)

    # ── 结构参考件（context）──
    # 1. 后盖与双液压油口
    g_rear = make_group('CTX_RearPortCover', 'context', (-4.2, 0, 0), label='Rear Port Housing & Fittings (Reference)', loc=(-1.95, 0, 0), parent=root)
    ring_obj('RearBody', 0.4, 1.42, 0.55, mats['cast'], bevel=0.05, parent=g_rear)
    ring_obj('RearFlange', 0.45, 1.78, 0.2, mats['cast'], bevel=0.03, parent=g_rear, loc=(0.32, 0, 0))
    for sy in (-0.85, 0.85):
        p = orient_z(hex_nut_obj('PortHex', 0.32, 0.14, 0.32, mats['steel'], parent=g_rear, loc=(0, sy, 1.55)))
        orient_z(cyl_obj('PortBoss', 0.26, 0.42, mats['dark_steel'], ir=0.13, parent=g_rear, loc=(0, sy, 1.85)))

    # 2. 旋转齿轮组（两个啮合直齿轮 + 配流铜板 + 轴承滚珠）
    g_rotor = make_group('CTX_GearRotors', 'context', (-2.1, 0, 0), label='Drive & Idler Gear Set (Reference)', loc=(-0.15, 0, 0), parent=root)
    g1 = gear_obj('DriveGear', 12, 1.08, 0.86, 0.24, 1.05, mats['steel'], parent=g_rotor, loc=(0, 0.80, 0))
    g2 = gear_obj('DrivenGear', 12, 1.08, 0.86, 0.24, 1.05, mats['steel'], parent=g_rotor, loc=(0, -0.80, 0))
    # 两齿轮外径 1.08 齿顶略啮合：间距 1.60 更合适
    g1.location.y = 0.82
    g2.location.y = -0.82
    cyl_obj('GearShaftL', 0.23, 2.2, mats['steel'], parent=g_rotor, loc=(-0.4, 0.82, 0))
    cyl_obj('GearShaftR', 0.23, 2.2, mats['steel'], parent=g_rotor, loc=(-0.4, -0.82, 0))
    # 黄铜配流盘（带 8 个配流窗口孔）
    vp_holes = [circle_pts(0, 0, 0.24, n=24)] + [circle_pts(0.82 * math.cos(a), 0.82 * math.sin(a), 0.15, n=18) for a in [i * math.pi / 4 for i in range(8)]]
    curve_plate_x('ValvePlate', circle_pts(0, 0, 1.30, n=64), vp_holes, 0.10, mats['brass'], parent=g_rotor, loc=(0.68, 0, 0))

    # 3. 中部剖切泵壳（顶部敞开 135°~405° 包角 270°，露出内部齿轮）+ 前安装法兰 + 铭牌
    g_body = make_group('CTX_PumpHousing', 'context', (0, 0, 0), label='Pump Housing Cutaway & Mounting Flange (Reference)', loc=(0, 0, 0), parent=root)
    hw = 0.82
    housing_prof = [(-hw, 1.52), (hw, 1.52), (hw, 1.88), (-hw, 1.88)]
    lathe_obj('HousingCutaway', housing_prof, mats['cast'], segments=72, arc=270.0, start_deg=135.0, parent=g_body)
    # 底部铸造加强筋与两侧安装耳
    ring_obj('FrontFlange', 0.55, 1.98, 0.26, mats['cast_light'], bevel=0.03, parent=g_body, loc=(0.95, 0, 0))
    ring_obj('RearFlange', 0.55, 1.94, 0.2, mats['cast'], bevel=0.03, parent=g_body, loc=(-0.95, 0, 0))
    # 安装法兰 4 个螺栓孔螺栓
    for ang in (45, 135, 225, 315):
        a = math.radians(ang)
        by, bz = 1.76 * math.cos(a), 1.76 * math.sin(a)
        hex_nut_obj('FlangeBolt', 0.14, 0.001, 0.16, mats['dark_steel'], parent=g_body, loc=(1.15, by, bz))
    # 品牌铭牌色块（侧面顶部边沿）
    box_bevel_obj('Nameplate', 0.75, 0.32, 0.06, mats[accent_key], parent=g_body, loc=(0.0, 1.72, 0.78), bevel=0.015)

    # 4. 前轴承端盖
    g_front = make_group('CTX_FrontCover', 'context', (2.5, 0, 0), label='Front Bearing Cover (Reference)', loc=(1.32, 0, 0), parent=root)
    ring_obj('FrontBell', 0.52, 1.46, 0.48, mats['cast_light'], bevel=0.04, parent=g_front)
    ring_obj('BearingOuterRace', 0.42, 0.84, 0.32, mats['dark_steel'], bevel=0.02, parent=g_front, loc=(-0.15, 0, 0))
    for k in range(10):
        a = 2.0 * math.pi * k / 10
        sphere_obj('BearingBall%d' % k, 0.11, mats['chrome'], parent=g_front, loc=(-0.15, 0.63 * math.cos(a), 0.63 * math.sin(a)))

    # 5. 花键输入主轴（自带末端 12 齿花键段）
    g_shaft = make_group('CTX_SplinedShaft', 'context', (5.6, 0, 0), label='Splined Drive Shaft (Reference)', loc=(1.5, 0, 0), parent=root)
    splined_shaft_obj('MainShaft', 0.40, 0.49, 4.8, 1.7, mats['steel'], loc=(0, 0, 0), parent=g_shaft, splines=12)

    # ── OEM 零件（每个 usage 一个可点击 Group）──
    # 先算每个零件的装配世界位置，方便套件子件精确对位
    assembled_positions = []
    for i, u in enumerate(usages):
        kind = u.get('part_kind', '')
        oem = u['oem_no']
        if kind == 'oil_seal':
            assembled_positions.append((1.58, 0.0, 0.0))   # 前轴承外侧轴封座
        elif kind == 'packing':
            assembled_positions.append((0.72, 0.0, 0.0))   # 轴颈盘根槽
        elif kind in ('foam_gasket', 'gasket_set'):
            # 后盖结合面垫片
            assembled_positions.append((-1.58 - i * 0.06, 0.0, 0.0))
        else:
            # 密封包：按变体分别锚定在法兰 O 圈槽 / 油口密封座 / 轴封腔
            slot = i % 3
            if slot == 0:
                assembled_positions.append((-1.58, 0.0, 0.0))  # 后盖密封圈面
            elif slot == 1:
                assembled_positions.append((1.12, 0.0, 0.0))   # 前法兰密封槽
            else:
                assembled_positions.append((0.2, -1.35, 0.95))  # 油道密封位

    for i, u in enumerate(usages):
        kind = u.get('part_kind', '')
        oem = u['oem_no']
        a_pos = assembled_positions[i]
        e_pos = fan_targets[i]
        exp_vec = (e_pos[0] - a_pos[0], e_pos[1] - a_pos[1], e_pos[2] - a_pos[2])
        pos_label = str(u.get('position_no') or '')
        qty = int(u.get('qty') or 0)
        grp = make_group('OEM_%d_%s' % (i + 1, oem), 'part', exp_vec, oem=oem,
                         label=short_label(u.get('name', oem)), kind=kind, pos=pos_label, qty=qty,
                         parent=root, loc=a_pos)

        if kind == 'oil_seal':
            lip_seal_obj('PumpLipSeal', 0.43, 0.76, 0.30, mats['nbr'], metal_case_mat=mats['steel'], parent=grp)
            # 附带一只 PTFE 挡圈（随包一起）
            sub, _ = place_sub_world(grp, a_pos, e_pos, (a_pos[0] - 0.22, 0, 0), (e_pos[0] - 0.55, e_pos[1], e_pos[2]))
            ring_obj('LipBackUp', 0.43, 0.68, 0.06, mats['ptfe'], parent=sub)

        elif kind == 'packing':
            # R26149：19×25.4×3.2mm 平截面橡胶盘根（按真实 ID/OD 比例）
            ring_obj('PackingSeal', 0.36, 0.485, 0.12, mats['nbr'], bevel=0.004, parent=grp)

        elif kind in ('foam_gasket', 'gasket_set'):
            # 平面垫片（水平贴于结合面 YZ 平面，垂直 X 轴）
            if kind == 'foam_gasket':
                sub = create_sub(grp, (0, 0, 0), (0, 0, 0))
                pts = rounded_rect_pts(2.9, 2.7, 0.5, steps=6)
                holes = [circle_pts(0, 0, 1.12, n=48)] + [circle_pts(1.2 * math.cos(a), 1.2 * math.sin(a), 0.11, n=16) for a in [k * math.pi / 2 + 0.4 for k in range(4)]]
                curve_plate_x('FoamHousingGasket', pts, holes, 0.11, mats['foam'], parent=sub, bevel=0.01)
            else:
                build_kit_contents(grp, mats, oem, variant_idx=i, kind='gasket_set', scale=1.15)

        else:
            # seal_kit：轴封类部件朝向装配时收拢在槽内，爆炸后扇成一圈 O 圈
            if a_pos[1] == 0 and a_pos[2] == 0:
                # 放在法兰/端盖密封槽圆周上（按半径 1.15 圆周排布，装配态即可见，爆炸时整体扇开）
                build_kit_contents(grp, mats, oem, variant_idx=i, kind='seal_kit', scale=0.80, spread=2.35)
            else:
                build_kit_contents(grp, mats, oem, variant_idx=i, kind='seal_kit', scale=0.78, spread=1.4)


# ---------------------------------------------------------------------------
# 总成二：转向油缸（剖切缸筒 + 镀铬活塞杆 + 活塞环槽 + 密封件按 BOM 上活塞/导向套）
# ---------------------------------------------------------------------------

def build_steering_cylinder_assembly(root, mats, spec):
    usages = spec['usages']
    n = len(usages)
    fan_targets = fan_ring_targets(n, radius=4.8, x_planes=3, x_step=2.8, start_deg=90.0)

    # 1. 剖切缸筒（270° 包角顶部开口，方便直视活塞与密封槽）
    g_barrel = make_group('CTX_CylinderBarrel', 'context', (0, 0, 0), label='Cylinder Barrel Cutaway (Reference)', loc=(0, 0, 0), parent=root)
    lathe_obj('BarrelShell', [(-2.3, 1.12), (2.3, 1.12), (2.3, 1.30), (-2.3, 1.30)], mats['cast_light'],
              segments=72, arc=270.0, start_deg=135.0, parent=g_barrel)
    # 缸筒底部基座与油口接头（在下方实体侧 -Z）
    for px in (-1.55, 1.35):
        cyl_obj('PortStand', 0.28, 0.42, mats['cast'], parent=g_barrel, loc=(px, 0, -1.42))
        # 竖直油口螺母沿 Z
        orient_z(hex_nut_obj('BarrelPortNut', 0.26, 0.12, 0.24, mats['steel'], parent=g_barrel, loc=(px, 0, -1.70)))

    # 2. 左端缸底耳环座
    g_cap = make_group('CTX_BaseEndCap', 'context', (-3.8, 0, 0), label='Base End Cap & Mounting Eye (Reference)', loc=(-2.42, 0, 0), parent=root)
    ring_obj('EndCap', 0.0, 1.30, 0.30, mats['cast'], bevel=0.03, parent=g_cap)
    # 把 EndCap 中 ir=0 的中心环实心填充：加一个圆盘盖
    cyl_obj('CapDisc', 1.29, 0.28, mats['cast'], parent=g_cap)
    box_bevel_obj('MountLug', 0.65, 0.65, 0.9, mats['cast'], parent=g_cap, loc=(-0.45, 0, -0.5), bevel=0.08)
    eye = torus_obj('MountEye', 0.46, 0.20, mats['cast'], parent=g_cap, loc=(-0.65, 0, -0.7))
    rotate_mesh_data(eye, Matrix.Rotation(math.pi / 2.0, 4, 'Z'))  # 环孔轴转到 Y

    # 3. 活塞头（带 3 道真实密封环槽）
    g_piston = make_group('CTX_PistonHead', 'context', (4.2, 0, 0), label='Piston with Seal Grooves (Reference)', loc=(0.15, 0, 0), parent=root)
    # 4 段凸环形成 3 道环槽
    for k, px in enumerate([-0.27, -0.09, 0.09, 0.27]):
        ring_obj('PistonLand%d' % k, 0.55, 1.10, 0.14, mats['steel'], bevel=0.012, parent=g_piston, loc=(px, 0, 0))
    ring_obj('PistonCore', 0.001, 1.02, 0.66, mats['steel'], parent=g_piston)
    # 活塞紧固螺母（右端）
    hex_nut_obj('PistonNut', 0.86, 0.001, 0.26, mats['dark_steel'], parent=g_piston, loc=(0.45, 0, 0))

    # 4. 镀铬活塞杆
    g_rod = make_group('CTX_ChromeRod', 'context', (7.4, 0, 0), label='Chrome Piston Rod (Reference)', loc=(1.3, 0, 0), parent=root)
    cyl_obj('RodBody', 0.55, 7.0, mats['chrome'], segments=64, parent=g_rod)
    # 杆端耳环
    box_bevel_obj('RodEyeNeck', 0.7, 0.62, 0.5, mats['steel'], parent=g_rod, loc=(3.75, 0, 0), bevel=0.08)
    rod_eye = torus_obj('RodEye', 0.48, 0.22, mats['steel'], parent=g_rod, loc=(4.25, 0, 0))
    rotate_mesh_data(rod_eye, Matrix.Rotation(math.pi / 2.0, 4, 'Z'))

    # 5. 缸口导向套 + 锁紧螺母 + 卡簧
    g_gland = make_group('CTX_GlandNut', 'context', (2.6, 0, 0), label='Rod Gland & Retainer Nut (Reference)', loc=(2.25, 0, 0), parent=root)
    hex_nut_obj('GlandHexNut', 1.32, 0.57, 0.36, mats['dark_steel'], parent=g_gland)
    ring_obj('GuideBush', 0.56, 1.11, 0.42, mats['brass'], bevel=0.02, parent=g_gland, loc=(-0.18, 0, 0))
    ring_obj('SnapRing', 1.11, 1.24, 0.07, mats['dark_steel'], arc=340.0, bevel=0.005, parent=g_gland, loc=(0.32, 0, 0))

    # ── OEM 零件 ──
    for i, u in enumerate(usages):
        kind = u.get('part_kind', '')
        oem = u['oem_no']
        qty = int(u.get('qty') or 1)
        pos_label = str(u.get('position_no') or '')
        e_pos = fan_targets[i]

        # 决定装配锚点（组原点）
        if kind == 'piston_ring':
            a_pos = (0.06, 0.0, 0.0)  # 活塞中间环槽
        elif kind == 'backup_ring':
            a_pos = (2.12, 0.0, 0.0)  # 导向套密封槽
        elif kind == 'o_ring':
            a_pos = (2.2, 0.0, 0.0)   # 导向套 O 圈槽
        else:
            # 套件：组装态紧凑放缸口外侧预装位置，爆炸后展开成完整套件明细
            a_pos = (-0.6, 0.0, 0.0) if len([x for x in usages if x.get('part_kind') != 'seal_kit']) == 0 else (3.05, 0.0, 0.0)
            if oem == 'K262193':
                a_pos = (0.15, 0.0, 0.0)

        exp_vec = (e_pos[0] - a_pos[0], e_pos[1] - a_pos[1], e_pos[2] - a_pos[2])
        grp = make_group('OEM_%d_%s' % (i + 1, oem), 'part', exp_vec, oem=oem,
                         label=short_label(u.get('name', oem)), kind=kind, pos=pos_label, qty=qty if qty else 1,
                         parent=root, loc=a_pos)

        if kind == 'piston_ring':
            # 379959R1 方截面活塞密封环（ID 58mm、厚 3.17mm）：青铜填充 PTFE 方形环
            ring_obj('SquarePistonSeal', 1.04, 1.14, 0.13, mats['filled_ptfe'], bevel=0.005, parent=grp)

        elif kind == 'backup_ring':
            # 379571R1 开口挡圈（qty=5）：真实 C 形开口（345° 弧）按 5 只装在导向套槽内，爆炸后逐片扇开
            n_rings = max(1, min(qty or 5, 6))
            for j in range(n_rings):
                ax = (2.02 + j * 0.10)
                a_w = (ax, 0.0, 0.0)
                e_w = (e_pos[0] + (j - (n_rings - 1) / 2.0) * 0.62, e_pos[1], e_pos[2])
                sub, _ = place_sub_world(grp, a_pos, e_pos, a_w, e_w)
                # 开口朝向交错角度，视觉更真实
                ring_obj('SplitBU_%d' % j, 0.58, 0.72, 0.065, mats['ptfe'], bevel=0.004,
                         arc=344.0, start_deg=(j * 27.0), parent=sub)

        elif kind == 'o_ring':
            # HNBR O 型圈（qty=5）：5 只绿色系 HNBR 圈分别坐在活塞内圈与导向套槽内，爆炸后扇开
            n_rings = max(1, min(qty or 5, 6))
            for j in range(n_rings):
                ax = 1.95 + j * 0.11 if j % 2 == 0 else (0.02 if j % 4 == 1 else 0.26)
                mr = 0.59 if ax > 1.5 else 0.72
                a_w = (ax, 0.0, 0.0)
                ang = math.radians(90 + j * 72)
                e_w = (e_pos[0] + (j - (n_rings - 1) / 2.0) * 0.42, e_pos[1] + 0.35 * math.cos(ang), e_pos[2] + 0.35 * math.sin(ang))
                sub, _ = place_sub_world(grp, a_pos, e_pos, a_w, e_w)
                torus_obj('HNBR_O%d' % j, mr, 0.062, mats['hnbr'], parent=sub)

        else:
            # 密封套件：55355C91 按 MyCNH BOM 结构定制（防尘圈×2、活塞方环、钢挡圈×2、O圈、挡圈），其它按通用大修包
            if oem == '55355C91':
                sc = 0.95
                # 两只蓝色聚氨酯防尘圈
                for j, dy in enumerate((-0.46, 0.46)):
                    sub, _ = place_sub_world(grp, a_pos, e_pos, (a_pos[0], dy, 0.18), (e_pos[0] - 0.8, e_pos[1] + dy * 1.7, e_pos[2] + 0.35))
                    ucup_obj('Wiper%d' % j, 0.20, 0.34, 0.20, mats['pu_blue'], parent=sub)
                # 活塞方环
                sub, _ = place_sub_world(grp, a_pos, e_pos, (a_pos[0], 0.0, -0.42), (e_pos[0], e_pos[1], e_pos[2] - 0.85))
                ring_obj('PistonSqSeal', 0.26, 0.36, 0.08, mats['filled_ptfe'], bevel=0.005, parent=sub)
                # 两只钢制保持架环
                for j, dz in enumerate((0.42, -0.05)):
                    sub, _ = place_sub_world(grp, a_pos, e_pos, (a_pos[0] + 0.12, 0.0, dz - 0.1), (e_pos[0] + 0.85, e_pos[1] + (0.4 if j == 0 else -0.4), e_pos[2] + 0.4))
                    ring_obj('Retainer%d' % j, 0.20, 0.31, 0.06, mats['steel'], parent=sub)
                # 5 只 NBR O 圈 + 3 只 PTFE 挡圈扇形排布
                for j in range(5):
                    ang = math.radians(j * 72)
                    ly, lz = 0.55 * math.cos(ang), 0.55 * math.sin(ang)
                    sub, _ = place_sub_world(grp, a_pos, e_pos, (a_pos[0] + 0.2, ly * 0.5, lz * 0.5), (e_pos[0] - 0.2, e_pos[1] + ly * 1.4, e_pos[2] + lz * 1.4))
                    torus_obj('KitOR%d' % j, 0.16, 0.036, mats['nbr'], parent=sub)
                for j in range(3):
                    ang = math.radians(36 + j * 120)
                    ly, lz = 0.78 * math.cos(ang), 0.78 * math.sin(ang)
                    sub, _ = place_sub_world(grp, a_pos, e_pos, (a_pos[0] + 0.28, ly * 0.35, lz * 0.35), (e_pos[0] + 0.35, e_pos[1] + ly * 1.35, e_pos[2] + lz * 1.35))
                    ring_obj('KitBU%d' % j, 0.14, 0.21, 0.045, mats['ptfe'], parent=sub)
            else:
                build_kit_contents(grp, mats, oem, variant_idx=i, kind='seal_kit', scale=0.95)


# ---------------------------------------------------------------------------
# 总成三：液压远程快换接头（母接头剖切 + 钢珠锁紧 + 滑套 + 弹簧 + 公接头阀芯）
# ---------------------------------------------------------------------------

def build_coupler_assembly(root, mats, spec):
    usages = spec['usages']
    n = len(usages)
    fan_targets = fan_ring_targets(n, radius=4.0, x_planes=2, x_step=3.2, start_deg=95.0)

    # 1. 母接头主阀体（六角体 + 内部腔体 + 钢珠保持架）
    g_fbody = make_group('CTX_FemaleBody', 'context', (-3.6, 0, 0), label='Female Coupler Body (Reference)', loc=(-1.2, 0, 0), parent=root)
    hex_nut_obj('FemaleHexBody', 1.22, 0.70, 0.95, mats['steel'], parent=g_fbody)
    ring_obj('FemaleBoreSleeve', 0.62, 1.05, 1.3, mats['cast_light'], bevel=0.03, parent=g_fbody, loc=(0.95, 0, 0))
    # 钢珠锁紧圈（12 颗滚珠外露在剖切窗）
    ring_obj('DetentRing', 0.88, 1.08, 0.28, mats['dark_steel'], arc=240.0, start_deg=60.0, parent=g_fbody, loc=(0.85, 0, 0))
    for k in range(10):
        a = 2.0 * math.pi * k / 10
        sphere_obj('DetentBall%d' % k, 0.11, mats['chrome'], parent=g_fbody, loc=(0.85, 0.76 * math.cos(a), 0.76 * math.sin(a)))

    # 2. 后连接六角尾座（母接头进油端）
    g_rear = make_group('CTX_FemaleTailNut', 'context', (-5.8, 0, 0), label='Inlet Tail Hex Nut (Reference)', loc=(-2.55, 0, 0), parent=root)
    hex_nut_obj('TailHex', 1.05, 0.44, 0.72, mats['steel'], parent=g_rear)
    ring_obj('TailTube', 0.40, 0.68, 0.7, mats['steel'], bevel=0.02, parent=g_rear, loc=(-0.55, 0, 0))

    # 3. 滚花可伸缩滑套（外圈 36 条轴向防滑筋）
    g_sleeve = make_group('CTX_KnurledSleeve', 'context', (0.4, 0, 3.6), label='Retractable Knurled Sleeve (Reference)', loc=(-0.15, 0, 0), parent=root)
    ring_obj('SleeveBody', 1.06, 1.28, 1.65, mats['steel'], bevel=0.03, parent=g_sleeve)
    for k in range(36):
        a = 2.0 * math.pi * k / 36
        # 只在顶部与两侧布置可见防滑筋
        box_bevel_obj('KnurlRib%d' % k, 1.45, 0.055, 0.055, mats['dark_steel'], parent=g_sleeve,
                      loc=(0, 1.285 * math.cos(a), 1.285 * math.sin(a)), bevel=0.01)

    # 4. 复位螺旋弹簧 + 锥阀芯
    g_spring = make_group('CTX_ReturnSpring', 'context', (-1.5, 0, -3.2), label='Coupler Return Spring (Reference)', loc=(-0.85, 0, 0), parent=root)
    spring_obj('MainSpring', 0.58, 0.065, 1.8, 7.5, mats['dark_steel'], parent=g_spring)

    g_poppet = make_group('CTX_PoppetValve', 'context', (0.6, 0, -3.4), label='Internal Poppet Valve Stem (Reference)', loc=(-0.45, 0, 0), parent=root)
    cyl_obj('PoppetStem', 0.16, 1.4, mats['chrome'], parent=g_poppet)
    lathe_obj('PoppetHead', [(-0.35, 0.14), (-0.12, 0.46), (0.08, 0.52), (0.08, 0.14)], mats['brass'], segments=48, parent=g_poppet, loc=(0.65, 0, 0))

    # 5. 公接头半体（锥头 + 密封颈槽 + 六角尾座）
    g_male = make_group('CTX_MaleNipple', 'context', (5.8, 0, 0), label='Male Coupler Nipple Half (Reference)', loc=(2.75, 0, 0), parent=root)
    lathe_obj('NippleNose', [(-1.05, 0.001), (0.35, 0.001), (0.35, 0.50), (0.12, 0.52), (-0.05, 0.56), (-0.65, 0.56), (-1.05, 0.32)],
              mats['steel'], segments=64, bevel=0.02, parent=g_male)
    ring_obj('NippleShoulder', 0.001, 0.92, 0.26, mats['steel'], bevel=0.02, parent=g_male, loc=(0.52, 0, 0))
    hex_nut_obj('MaleHex', 1.02, 0.30, 0.62, mats['steel'], parent=g_male, loc=(0.95, 0, 0))
    cyl_obj('MaleTail', 0.62, 0.9, mats['steel'], ir=0.28, parent=g_male, loc=(1.7, 0, 0))

    # ── OEM 快换接头密封包 ──
    assembled_seats = [
        # (锚点世界位置, 鼻圈放置位置 or None)
        ((-0.3, 0.0, 0.0), (2.0, 0.0, 0.0)),
        ((-1.9, 0.0, 0.0), None),
        ((0.6, 0.0, 0.0), (1.95, 0.0, 0.0)),
    ]
    for i, u in enumerate(usages):
        oem = u['oem_no']
        a_pos, nose_pos = assembled_seats[i % len(assembled_seats)]
        e_pos = fan_targets[i]
        exp_vec = (e_pos[0] - a_pos[0], e_pos[1] - a_pos[1], e_pos[2] - a_pos[2])
        grp = make_group('OEM_%d_%s' % (i + 1, oem), 'part', exp_vec, oem=oem,
                         label=short_label(u.get('name', oem)), kind='seal_kit', qty=int(u.get('qty') or 1),
                         parent=root, loc=a_pos)

        # 接头滑套主密封圈（套在滑套内孔槽位）— 作为套件内一个大号主角 O 圈
        sub, _ = place_sub_world(grp, a_pos, e_pos, (a_pos[0], 0.0, 0.0), (e_pos[0], e_pos[1], e_pos[2]))
        torus_obj('BarrelORing', 1.08, 0.09, mats['nbr'], parent=sub)
        # 其余密封包零件环绕展开
        build_kit_contents(grp, mats, oem, variant_idx=i, kind='seal_kit', scale=0.72)
        # 若提供 nose_pos：公接头鼻部主 O 圈直接坐在公接头鼻尖密封槽内，爆炸时从公接头上脱出
        if nose_pos is not None:
            nsub, _ = place_sub_world(grp, a_pos, e_pos, nose_pos, (e_pos[0] + 1.8, e_pos[1] + 0.6, e_pos[2] + 0.4))
            torus_obj('NippleNoseORing', 0.57, 0.085, mats['viton'], parent=nsub)


# ---------------------------------------------------------------------------
# 总成四 A：后桥液压升降盖与模切垫片套件（538649R93，含 3 O 圈，竖向 Z 爆炸）
# ---------------------------------------------------------------------------

def build_lift_cover_assembly(root, mats, spec):
    usages = spec['usages']
    n = len(usages)
    targets = fan_ring_targets(n, radius=1.6, x_planes=n, x_step=3.2, start_deg=90.0)
    # 升降盖竖向爆炸：gasket 与 O 圈在盖与箱体之间分层抬升
    fan_targets = [(0.0, -0.3 * (i - (n - 1) / 2.0), 2.0 + 1.3 * i) for i in range(n)]

    # 1. 后桥变速箱顶面法兰座圈（下方结构参考）
    g_flange = make_group('CTX_TransmissionFlange', 'context', (0, 0, -2.2), label='Transmission Housing Top Flange (Reference)', loc=(0, 0, -0.55), parent=root)
    outer = rounded_rect_pts(6.4, 5.4, 0.8, steps=8)
    inner = rounded_rect_pts(4.9, 3.9, 0.5, steps=6)
    bolt_xy = [(-2.85, -2.1), (-2.85, 0), (-2.85, 2.1), (2.85, -2.1), (2.85, 0), (2.85, 2.1), (-1.4, -2.35), (1.4, -2.35), (-1.4, 2.35), (1.4, 2.35)]
    holes = [inner] + [circle_pts(px, py, 0.17, n=20) for (px, py) in bolt_xy]
    curve_plate_x('FlangeRim', outer, holes, 0.55, mats['cast'], axis='Z', parent=g_flange, bevel=0.03)
    # 螺栓（竖直六角螺栓头）
    for k, (bx, by) in enumerate(bolt_xy):
        bobj = orient_z(hex_nut_obj('BoltZ%d' % k, 0.22, 0.001, 0.22, mats['steel'], parent=g_flange, loc=(0, 0, 0)))
        bobj.location = (bx, by, 0.36)

    # 2. 铸铁液压升降盖壳体（上方抬起结构参考）
    g_cover = make_group('CTX_LiftCoverHousing', 'context', (0, 0, 4.6), label='Hydraulic Lift Cover Casting (Reference)', loc=(0, 0, 1.25), parent=root)
    c_outer = rounded_rect_pts(5.9, 4.9, 0.8, steps=8)
    cover_holes = [circle_pts(px, py, 0.16, n=16) for (px, py) in bolt_xy]
    curve_plate_x('CoverFlangePlate', c_outer, cover_holes, 0.35, mats['cast'], axis='Z', parent=g_cover, loc=(0, 0, -0.85), bevel=0.03)
    box_bevel_obj('CoverBodyLower', 4.9, 4.0, 1.15, mats['cast'], parent=g_cover, loc=(0, 0, -0.1), bevel=0.28)
    box_bevel_obj('CoverBodyTopRib', 3.6, 2.4, 0.45, mats['cast'], parent=g_cover, loc=(0, 0.15, 0.65), bevel=0.18)
    # 升降摇臂轴壳体凸台（沿 X 横贯）
    cyl_obj('RockshaftBoss', 0.62, 6.4, mats['cast'], ir=0.0, bevel=0.04, parent=g_cover, loc=(0, -1.45, -0.25))
    # 顶部油口螺母（竖直六角黄铜接头）
    th = orient_z(hex_nut_obj('LiftPortNut', 0.34, 0.14, 0.3, mats['brass'], parent=g_cover, loc=(0, 0, 0)))
    th.location = (1.25, 0.85, 0.95)
    # 油道孔凸台（O 圈坐落孔，沿 Z 竖直环）
    oil_ports = [(1.35, 1.35), (-1.35, 1.35), (0.0, -0.65)]
    for (ox, oy) in oil_ports:
        ob = ring_obj('OilPortBoss', 0.22, 0.34, 0.12, mats['steel'], parent=g_cover, loc=(0, 0, 0))
        orient_z(ob)
        ob.location = (ox, oy, -1.0)

    # ── OEM 升降盖垫片套件（含 3 O 圈）──
    for i, u in enumerate(usages):
        oem = u['oem_no']
        a_pos = (0.0, 0.0, 0.05)  # 夹在顶面法兰与升降盖之间的贴合面
        e_pos = fan_targets[i] if i < len(fan_targets) else (0.0, 0.0, 2.0)
        # 爆炸时垫片升到法兰上方一层，O 圈再略高并错开位置
        e_pos = (0.0, 0.0, 1.9 + i * 1.2)
        exp_vec = (e_pos[0] - a_pos[0], e_pos[1] - a_pos[1], e_pos[2] - a_pos[2])
        grp = make_group('OEM_%d_%s' % (i + 1, oem), 'part', exp_vec, oem=oem,
                         label=short_label(u.get('name', oem)), kind=u.get('part_kind', 'gasket_kit'),
                         pos=str(u.get('position_no') or ''), qty=int(u.get('qty') or 1), parent=root, loc=a_pos)

        # 主模切异形垫片：大外轮廓 + 内窗 + 10 螺栓孔 + 3 油道孔
        g_outer = rounded_rect_pts(6.05, 5.05, 0.82, steps=8)
        g_inner = rounded_rect_pts(4.85, 3.85, 0.52, steps=6)
        g_holes = [g_inner] + [circle_pts(px, py, 0.18, n=20) for (px, py) in bolt_xy]
        for (ox, oy) in oil_ports:
            g_holes.append(circle_pts(ox, oy, 0.23, n=20))
        gsub, _ = place_sub_world(grp, a_pos, e_pos, a_pos, e_pos)
        curve_plate_x('LiftCoverDieCutGasket', g_outer, g_holes, 0.085, mats['fibre'], axis='Z', parent=gsub, bevel=0.012)

        # 套件内 3 只 O 圈（坐在 3 个油道孔槽内）——爆炸时抬升到垫片上方并横向扇开，直观展示「含 3 O-Rings」
        for j, (ox, oy) in enumerate(oil_ports):
            ow = (ox, oy, 0.06)
            ew = (ox + (j - 1) * 0.65, oy + 1.1, e_pos[2] + 0.95)
            osub, _ = place_sub_world(grp, a_pos, e_pos, ow, ew)
            torus_obj('IncludedORing%d' % j, 0.235, 0.052, mats['nbr'], parent=osub)

        # 升降盖油道钻孔辅助密封圈参考（经销商提示的易漏配项，用铜垫圈外形区分材质）
        for j in range(3):
            ang = math.radians(210 + j * 55)
            cw_x, cw_y = 1.75 * math.cos(ang), 1.45 * math.sin(ang)
            cwsub, _ = place_sub_world(grp, a_pos, e_pos, (cw_x, cw_y, 0.08), (cw_x * 1.35, cw_y * 1.35, e_pos[2] + 0.45))
            ring_obj('AuxSealWasher%d' % j, 0.16, 0.26, 0.045, mats['copper'], parent=cwsub)


# ---------------------------------------------------------------------------
# 总成四 B：负荷控制轴密封（R79779 纯塑料/PTFE 平封，rockshaft 负荷传感壳体）
# ---------------------------------------------------------------------------

def build_load_control_shaft_assembly(root, mats, spec):
    usages = spec['usages']
    n = len(usages)
    fan_targets = fan_ring_targets(n, radius=4.0, x_planes=2, x_step=3.5, start_deg=90.0)

    # 负荷控制/传感壳体剖切轴套座
    g_house = make_group('CTX_LoadControlHousing', 'context', (0, 0, -1.2), label='Load Control Bore Housing Cutaway (Reference)', loc=(0, 0, 0), parent=root)
    lathe_obj('BoreBossCutaway', [(-1.25, 0.66), (1.25, 0.66), (1.25, 1.52), (-1.25, 1.52)], mats['cast'],
              segments=72, arc=255.0, start_deg=135.0, parent=g_house)
    flange_holes = [circle_pts(0, 0, 1.62, n=48)] + [circle_pts(1.85 * math.cos(a), 1.85 * math.sin(a), 0.14, n=16) for a in [0.78, 2.36, 3.92, 5.5]]
    curve_plate_x('BoreFlangePlate', circle_pts(0, 0, 2.2, n=48), flange_holes, 0.28, mats['cast'], parent=g_house, loc=(-1.05, 0, 0))

    # 负荷控制十字轴（Rockshaft）
    g_shaft = make_group('CTX_ControlShaft', 'context', (5.6, 0, 0), label='Load Control Cross Shaft (Reference)', loc=(0, 0, 0), parent=root)
    cyl_obj('RockshaftBody', 0.64, 7.6, mats['steel'], segments=64, parent=g_shaft)
    # 轴端环槽卡簧与防尘垫圈
    ring_obj('ShaftCirclip', 0.64, 0.78, 0.08, mats['dark_steel'], arc=345.0, parent=g_shaft, loc=(-2.9, 0, 0))
    # 锻造控制臂（在轴右外端向上竖立的杆臂，YZ 平面轮廓沿 X 厚 0.32）
    arm_pts = rounded_rect_pts(0.85, 2.6, 0.38, steps=5)
    curve_plate_x('ControlArm', arm_pts, [circle_pts(0.0, 0.95, 0.24, n=20)], 0.32, mats['dark_steel'], axis='X', parent=g_shaft, loc=(2.9, 0.0, 0.75))

    # 轴承衬套参考件
    g_bush = make_group('CTX_BushingSleeve', 'context', (-3.8, 0, 0), label='Bearing Bush Sleeve (Reference)', loc=(-1.0, 0, 0), parent=root)
    ring_obj('BronzeBush', 0.65, 0.84, 0.55, mats['brass'], bevel=0.015, parent=g_bush)

    for i, u in enumerate(usages):
        oem = u['oem_no']
        a_pos = (0.55, 0.0, 0.0)
        e_pos = fan_targets[i]
        exp_vec = (e_pos[0] - a_pos[0], e_pos[1] - a_pos[1], e_pos[2] - a_pos[2])
        grp = make_group('OEM_%d_%s' % (i + 1, oem), 'part', exp_vec, oem=oem,
                         label=short_label(u.get('name', oem)), kind=u.get('part_kind', 'piston_ring'),
                         pos=str(u.get('position_no') or ''), qty=int(u.get('qty') or 1), parent=root, loc=a_pos)

        # R79779：ID 28 × OD 43.6 × 宽 5.5 mm 纯塑料/PTFE 平封环（plain 截面，官方标 plastic）
        sub, _ = place_sub_world(grp, a_pos, e_pos, (0.55, 0.0, 0.0), (e_pos[0], e_pos[1], e_pos[2]))
        ring_obj('LoadControlPlainSeal', 0.64, 0.98, 0.34, mats['ptfe'], bevel=0.01, parent=sub)
        # 成对密封圈第二只（Walts 成对包装提示）：在轴封内侧，爆炸时并列排开
        sub2, _ = place_sub_world(grp, a_pos, e_pos, (0.15, 0.0, 0.0), (e_pos[0] + 0.75, e_pos[1], e_pos[2]))
        ring_obj('LoadControlSealPair2', 0.64, 0.98, 0.34, mats['ptfe'], bevel=0.01, parent=sub2)


# ---------------------------------------------------------------------------
# 总成五：SCV 多路选择控制阀（阀体油口 + 阀芯台肩沟槽 + RE10924 O 圈包上阀芯/端盖）
# ---------------------------------------------------------------------------

def build_scv_valve_assembly(root, mats, spec):
    usages = spec['usages']
    n = len(usages)
    fan_targets = fan_ring_targets(n, radius=4.6, x_planes=2, x_step=4.2, start_deg=90.0)

    # 阀体铸件（圆角矩形截面沿 X 拉伸，带内孔 r=0.56）
    g_body = make_group('CTX_SCVBody', 'context', (0, 0, 0), label='SCV Cast Valve Body (Reference)', loc=(0, 0, 0), parent=root)
    body_outer = rounded_rect_pts(3.0, 2.9, 0.55, steps=6)
    body_holes = [circle_pts(0, 0, 0.56, n=48)]
    curve_plate_x('SCVBodyBlock', body_outer, body_holes, 4.2, mats['cast'], parent=g_body, bevel=0.02)
    # 4 个顶部工作油口（P / A / B / T）
    for k, px in enumerate((-1.45, -0.5, 0.5, 1.45)):
        # 竖直圆凸台 + 竖直六角螺母
        boss = cyl_obj('ValvePortBoss%d' % k, 0.30, 0.45, mats['cast'], ir=0.14, parent=g_body, loc=(0, 0, 0))
        rotate_mesh_data(boss, Matrix.Rotation(-math.pi / 2.0, 4, 'Y'))
        boss.location = (px, 0.85, 1.62)
        nut = hex_nut_obj('ValvePortHex%d' % k, 0.32, 0.14, 0.24, mats['steel'], parent=g_body, loc=(0, 0, 0))
        orient_z(nut)
        nut.location = (px, 0.85, 1.98)

    # 左右端盖
    for side, sx in (('L', -2.25), ('R', 2.25)):
        g_cap = make_group('CTX_EndCap_' + side, 'context', (-3.4 if side == 'L' else 3.4, 0, 0),
                           label=('SCV End Cover (' + side + ') (Reference)'), loc=(sx, 0, 0), parent=root)
        ring_obj('CapRing', 0.0, 1.38, 0.32, mats['cast_light'], bevel=0.03, parent=g_cap)
        cyl_obj('CapPlate', 1.36, 0.32, mats['cast_light'], parent=g_cap)

    # 精密阀芯（真实台肩 lands 与 neck 沟槽车削轮廓）
    g_spool = make_group('CTX_SCVSpool', 'context', (7.2, 0, 0), label='SCV Metering Spool with Lands (Reference)', loc=(0, 0, 0), parent=root)
    # 阀芯总长 6.2：4 个台肩（r=0.54）夹 5 段颈槽（r=0.36）+ 右端手柄杆
    prof = []
    x_cursor = -3.1
    widths = [(0.62, 0.36), (0.22, 0.54), (0.52, 0.36), (0.62, 0.54), (0.52, 0.36), (0.62, 0.54), (0.52, 0.36), (0.22, 0.54), (1.45, 0.24)]
    prof.append((x_cursor, 0.001))
    for (wl, rr) in widths:
        prof.append((x_cursor, rr))
        prof.append((x_cursor + wl, rr))
        x_cursor += wl
    prof.append((x_cursor, 0.001))
    lathe_obj('SpoolTurned', prof, mats['chrome'], segments=64, bevel=0.008, parent=g_spool)
    # 阀芯复位弹簧（在阀芯左段内，弹簧也作为一个参考件）
    g_spr = make_group('CTX_SpoolSpring', 'context', (-4.8, 0, 0), label='Spool Return Spring (Reference)', loc=(-3.2, 0, 0), parent=root)
    spring_obj('SpoolSpringCoil', 0.42, 0.055, 1.6, 6.0, mats['dark_steel'], parent=g_spr)

    for i, u in enumerate(usages):
        oem = u['oem_no']
        a_pos = (0.0, 0.0, 0.0)
        e_pos = fan_targets[i]
        exp_vec = (e_pos[0] - a_pos[0], e_pos[1] - a_pos[1], e_pos[2] - a_pos[2])
        grp = make_group('OEM_%d_%s' % (i + 1, oem), 'part', exp_vec, oem=oem,
                         label=short_label(u.get('name', oem)), kind=u.get('part_kind', 'seal_kit'),
                         pos=str(u.get('position_no') or ''), qty=int(u.get('qty') or 1), parent=root, loc=a_pos)

        # RE10924：4 只主阀杆密封 O 圈坐在 4 道阀芯颈槽上（装配态就在槽里！爆炸时径向抬离阀芯）+ 2 只端盖大 O 圈 + 挡圈
        neck_xs = [-2.66, -1.80, -0.38, 1.44]
        e_base = fan_targets[i]
        for j, nx in enumerate(neck_xs):
            ow = (nx, 0.0, 0.0)
            # 围绕阀芯上方环形散开的扇面位置
            ew = (e_base[0] + (j - 1.5) * 0.85, e_base[1] + (j - 1.5) * 0.35, e_base[2] + 0.3)
            sub, _ = place_sub_world(grp, a_pos, e_pos, ow, ew)
            torus_obj('SpoolNeckOR%d' % j, 0.38, 0.062, mats['nbr'], parent=sub)
            # 每只 O 圈旁配 1 只 PTFE 挡圈
            ew_b = (ew[0] + 0.28, ew[1], ew[2])
            sub_b, _ = place_sub_world(grp, a_pos, e_pos, (nx + 0.10, 0.0, 0.0), ew_b)
            ring_obj('SpoolBUR%d' % j, 0.37, 0.48, 0.04, mats['ptfe'], parent=sub_b)

        # 左右端盖外周 O 圈（两只大号黑色 O 圈）
        for j, cx in enumerate((-2.08, 2.08)):
            ow = (cx, 0.0, 0.0)
            ew = (e_base[0] + (-1.5 if j == 0 else 1.5), e_base[1] - 0.8, e_base[2] - 0.4)
            sub, _ = place_sub_world(grp, a_pos, e_pos, ow, ew)
            torus_obj('EndCapOR%d' % j, 1.30, 0.075, mats['nbr'], parent=sub)


# ---------------------------------------------------------------------------
# 通用路由：为每个设备系统选择总成模板
# ---------------------------------------------------------------------------

def build_for_spec(spec, mats):
    root = bpy.data.objects.new('MRO_Exploded_Root', None)
    root.empty_display_size = 0.5
    bpy.context.scene.collection.objects.link(root)
    root['schema'] = 'mro-exploded-3d.v1'
    root['equipment_slug'] = spec['eq_slug']
    root['system_slug'] = spec['system_slug']

    eq_slug = spec['eq_slug']
    sys_slug = spec['system_slug']
    accent = 'green_paint' if 'john-deere' in eq_slug else 'red_paint'

    if sys_slug in ('hydraulic-pump', 'hydraulic-steering'):
        build_pump_assembly(root, mats, spec, accent)
    elif sys_slug == 'steering-cylinder':
        build_steering_cylinder_assembly(root, mats, spec)
    elif sys_slug == 'remote-coupler':
        build_coupler_assembly(root, mats, spec)
    elif sys_slug == 'scv-valve':
        build_scv_valve_assembly(root, mats, spec)
    elif sys_slug == 'lift-hitch':
        if 'case-ih' in eq_slug:
            build_lift_cover_assembly(root, mats, spec)
        else:
            build_load_control_shaft_assembly(root, mats, spec)
    else:
        build_pump_assembly(root, mats, spec, accent)

    # 每个子件补齐最小 meshes 平滑与法线一致性
    return root


# ---------------------------------------------------------------------------
# 导出 GLB（Draco 压缩）与可选 Cycles 预览图
# ---------------------------------------------------------------------------

def select_hierarchy(root):
    bpy.ops.object.select_all(action='DESELECT')
    stack = [root]
    count = 0
    while stack:
        obj = stack.pop()
        obj.select_set(True)
        count += 1
        stack.extend(list(obj.children))
    bpy.context.view_layer.objects.active = root
    return count


def export_glb(out_path):
    bpy.ops.export_scene.gltf(
        filepath=out_path,
        export_format='GLB',
        use_selection=True,
        export_extras=True,
        export_yup=True,
        export_apply=False,
        export_texcoords=False,
        export_normals=True,
        export_materials='EXPORT',
        export_cameras=False,
        export_lights=False,
        export_animations=False,
        export_skins=False,
        export_morph=False,
        export_draco_mesh_compression_enable=True,
        export_draco_mesh_compression_level=7,
        export_draco_position_quantization=14,
        export_draco_normal_quantization=10,
        export_draco_color_quantization=8,
    )


def render_preview(png_path, root):
    # 添加仅用于渲染的场景：地面柔光板 + 三盏灯 + 正交透视相机
    scene = bpy.context.scene
    # 地面（无阴影接收需求的纯展示浅灰背景）
    bpy.ops.mesh.primitive_plane_add(size=60, location=(0, 0, -3.6))
    floor = bpy.context.view_layer.objects.active
    fmat = make_mat('FloorPreview', (0.92, 0.94, 0.96, 1.0), metallic=0.0, roughness=0.85)
    floor.data.materials.append(fmat)

    world = bpy.data.worlds.new('PreviewWorld') if not bpy.data.worlds else bpy.data.worlds[0]
    scene.world = world
    world.use_nodes = True
    bg = world.node_tree.nodes.get('Background')
    if bg:
        bg.inputs[0].default_value = (0.92, 0.94, 0.97, 1.0)
        bg.inputs[1].default_value = 0.65

    # 灯光
    def add_area(name, loc, energy, size):
        ld = bpy.data.lights.new(name, type='AREA')
        ld.energy = energy
        ld.size = size
        lo = bpy.data.objects.new(name, ld)
        scene.collection.objects.link(lo)
        lo.location = loc
        direction = Vector((0, 0, 0)) - Vector(loc)
        lo.rotation_euler = direction.to_track_quat('-Z', 'Y').to_euler()
        return lo

    add_area('KeyLight', (8, -10, 14), 1400, 8)
    add_area('FillLight', (-10, -6, 6), 900, 7)
    add_area('RimLight', (4, 12, 10), 1200, 6)

    cam_d = bpy.data.cameras.new('PreviewCam')
    cam_d.type = 'ORTHO'
    cam_d.ortho_scale = 19.0
    cam = bpy.data.objects.new('PreviewCam', cam_d)
    scene.collection.objects.link(cam)
    cam.location = (14, -18, 11)
    direction = Vector((0, 0, 0.4)) - Vector(cam.location)
    cam.rotation_euler = direction.to_track_quat('-Z', 'Y').to_euler()
    scene.camera = cam

    scene.render.engine = 'CYCLES'
    scene.cycles.device = 'CPU'
    scene.cycles.samples = 28
    scene.cycles.use_denoising = True
    scene.render.resolution_x = 960
    scene.render.resolution_y = 600
    scene.render.resolution_percentage = 100
    scene.render.image_settings.file_format = 'PNG'
    scene.render.film_transparent = False
    scene.render.filepath = png_path

    # 预览展示接近完全爆炸状态（0.88），方便海报/无 WebGL 兜底图直接看清所有密封件位置
    factor = 0.88
    saved = []
    for obj in bpy.context.scene.objects:
        e = obj.get('explode') if obj.type == 'EMPTY' else None
        if e is not None:
            ev = Vector((float(e[0]), float(e[1]), float(e[2])))
            saved.append((obj, obj.location.copy()))
            obj.location = obj.location + Vector((ev.x * factor, ev.y * factor, ev.z * factor))
    bpy.context.view_layer.update()

    # 自动计算世界包围盒并居中相机
    mins = Vector((1e9, 1e9, 1e9))
    maxs = Vector((-1e9, -1e9, -1e9))
    stack = list(root.children_recursive)
    for o in stack:
        if o.type != 'MESH':
            continue
        for corner in o.bound_box:
            wc = o.matrix_world @ Vector(corner)
            mins.x = min(mins.x, wc.x); mins.y = min(mins.y, wc.y); mins.z = min(mins.z, wc.z)
            maxs.x = max(maxs.x, wc.x); maxs.y = max(maxs.y, wc.y); maxs.z = max(maxs.z, wc.z)
    center = (mins + maxs) * 0.5
    dims = maxs - mins
    cam.location = center + Vector((14, -18, 12)).normalized() * (dims.length + 6.0)
    direction = center - Vector(cam.location)
    cam.rotation_euler = direction.to_track_quat('-Z', 'Y').to_euler()
    cam_d.ortho_scale = max(max(dims.x, dims.y) * 1.05, dims.z * 1.62) + 1.8
    floor.location = (center.x, center.y, mins.z - 0.9)

    bpy.ops.render.render(write_still=True)
    # 恢复位置并删掉渲染辅助对象
    for (obj, loc0) in saved:
        obj.location = loc0
    bpy.data.objects.remove(floor, do_unlink=True)
    bpy.data.objects.remove(cam, do_unlink=True)


def main():
    argv = sys.argv[sys.argv.index('--') + 1:] if '--' in sys.argv else []
    specs_path = argv[0] if len(argv) > 0 else 'dev/tmp/mro-3d/model-specs.json'
    out_dir = argv[1] if len(argv) > 1 else 'app/code/Weline/MroParts/view/statics/models'
    render_dir = None
    only_filter = None
    blend_dir = None
    if '--blend-dir' in argv:
        blend_dir = argv[argv.index('--blend-dir') + 1]
        os.makedirs(blend_dir, exist_ok=True)
    if '--render-dir' in argv:
        render_dir = argv[argv.index('--render-dir') + 1]
        os.makedirs(render_dir, exist_ok=True)
    if '--only' in argv:
        only_filter = argv[argv.index('--only') + 1]
    os.makedirs(out_dir, exist_ok=True)

    specs = json.load(open(specs_path, encoding='utf-8'))
    mats = build_materials()
    manifest = {'generator': 'Blender 4.2 LTS parametric bpy', 'compression': 'KHR_draco_mesh_compression level 7', 'models': {}}

    for spec in specs:
        key = '%s/%s' % (spec['eq_slug'], spec['system_slug'])
        file_key = '%s__%s' % (spec['eq_slug'], spec['system_slug'])
        if only_filter and only_filter != key and only_filter != file_key:
            continue
        clear_scene()
        mats = build_materials()
        root = build_for_spec(spec, mats)
        obj_count = select_hierarchy(root)
        tris = 0
        for obj in bpy.context.selected_objects:
            if obj.type == 'MESH':
                me = obj.data
                tris += sum(len(p.vertices) - 2 for p in me.polygons)
        glb_path = os.path.join(out_dir, file_key + '.glb')
        export_glb(glb_path)
        if blend_dir:
            bpy.ops.wm.save_as_mainfile(filepath=os.path.join(blend_dir, file_key + '.blend'), compress=True)
        size = os.path.getsize(glb_path)
        oem_keys = sorted({u['oem_no'] for u in spec['usages']})
        manifest['models'][key] = {
            'file': file_key + '.glb',
            'bytes': size,
            'objects': obj_count,
            'triangles': tris,
            'oems': oem_keys,
            'bom_count': len(spec['usages']),
        }
        print('EXPORTED %s -> %d bytes, objs=%d, tris=%d, oems=%s' % (key, size, obj_count, tris, ','.join(oem_keys)), flush=True)
        if render_dir:
            render_preview(os.path.join(render_dir, file_key + '.png'), root)
        bpy.context.view_layer.update()

    manifest_name = 'manifest.json' if only_filter is None else ('manifest-part-%s.json' % only_filter.replace('/', '__'))
    with open(os.path.join(out_dir, manifest_name), 'w', encoding='utf-8') as f:
        json.dump(manifest, f, ensure_ascii=False, indent=2)
    print('DONE. Manifest written to', manifest_name, flush=True)


if __name__ == '__main__':
    main()

