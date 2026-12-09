import * as THREE from 'three'
import { OrbitControls } from 'three/examples/jsm/controls/OrbitControls.js'

/**
 * 3D-Szene eines Raums oder Racks (#74). Einheiten in Metern, Daten aus GET /locations/{id}/scene (cm).
 * Boden in der x-z-Ebene: x nach rechts, die Raumvorderkante (y_cm = 0) liegt bei z = 0, der Raum reicht
 * nach hinten bis z = −Tiefe. Rack-Fronten zeigen bei Drehung 0 nach vorn (+z, zur Kamera).
 * Die Vue-Ansicht steuert Filter, Färbung und Kamera und zeigt Tooltips.
 */
const CM = 0.01
const HE = 4.445 * CM
const RAIL_WIDTH = 48.26 * CM // 19 Zoll
const DEPTH_BY_TYPE = { patchpanel: 12, net_outlet: 8, pdu: 10, switch: 30, router: 30, firewall: 35, gateway: 30, access_point: 20, server: 75, storage: 70, ups: 60 }
export const TYPE_COLORS = {
  switch: '#1d4ed8', router: '#0369a1', firewall: '#b91c1c', gateway: '#0369a1', access_point: '#0f766e',
  patchpanel: '#374151', server: '#6d28d9', storage: '#7c3aed', pdu: '#b45309', ups: '#a16207',
}
export const MEDIUM_COLORS = { copper: '#3b82f6', fiber: '#f59e0b', power: '#ef4444' }
export const PHASE_COLORS = { L1: '#ef4444', L2: '#eab308', L3: '#3b82f6', multi: '#a855f7', none: '#4b5563' }
const CABLE_RADIUS = { copper: 0.35 * CM, fiber: 0.25 * CM, power: 0.55 * CM }

function textTexture(text, { width = 512, height = 64, color = '#ffffff', background = null, font = 'bold 34px sans-serif' } = {}) {
  const canvas = document.createElement('canvas')
  canvas.width = width
  canvas.height = height
  const ctx = canvas.getContext('2d')
  if (background) {
    ctx.fillStyle = background
    ctx.fillRect(0, 0, width, height)
  }
  ctx.fillStyle = color
  ctx.font = font
  ctx.textBaseline = 'middle'
  let label = text
  while (ctx.measureText(label).width > width - 24 && label.length > 3) label = label.slice(0, -2)
  if (label !== text) label = label.slice(0, -1) + '…'
  if (background) {
    // Kontur, damit weiße Schrift auch auf hellen Gerätefarben lesbar bleibt
    ctx.lineWidth = 6
    ctx.strokeStyle = 'rgba(0,0,0,0.55)'
    ctx.strokeText(label, 12, height / 2)
  }
  ctx.fillText(label, 12, height / 2)
  const texture = new THREE.CanvasTexture(canvas)
  texture.colorSpace = THREE.SRGBColorSpace
  texture.anisotropy = 4
  return texture
}

function heat(ratio) {
  // grün → gelb → rot
  const c = new THREE.Color()
  c.setHSL(Math.max(0, 0.33 - Math.min(1, ratio) * 0.33), 0.75, 0.45)
  return c
}

export class Scene3D {
  constructor(container) {
    this.container = container
    this.scene = new THREE.Scene()
    this.scene.background = new THREE.Color('#0b1020')
    this.camera = new THREE.PerspectiveCamera(45, 1, 0.05, 200)
    this.renderer = new THREE.WebGLRenderer({ antialias: true, preserveDrawingBuffer: true })
    this.renderer.setPixelRatio(Math.min(window.devicePixelRatio, 2))
    this.renderer.outputColorSpace = THREE.SRGBColorSpace
    container.appendChild(this.renderer.domElement)
    this.controls = new OrbitControls(this.camera, this.renderer.domElement)
    this.controls.enableDamping = true
    this.controls.maxPolarAngle = Math.PI * 0.495

    this.scene.add(new THREE.HemisphereLight('#ffffff', '#334155', 1.6))
    const sun = new THREE.DirectionalLight('#ffffff', 1.4)
    sun.position.set(4, 8, -6)
    this.scene.add(sun)

    this.root = new THREE.Group()
    this.scene.add(this.root)
    this.raycaster = new THREE.Raycaster()
    this.pickables = []
    this.cableMeshes = []
    this.deviceMeshes = []
    this.rackGroups = {}
    this.options = { media: { copper: true, fiber: true, power: true }, planned: true, colorBy: 'type' }

    this.resizeObserver = new ResizeObserver(() => this.resize())
    this.resizeObserver.observe(container)
    this.resize()
    const loop = () => {
      this.frame = requestAnimationFrame(loop)
      this.controls.update()
      this.renderer.render(this.scene, this.camera)
    }
    loop()
  }

  resize() {
    const { clientWidth: w, clientHeight: h } = this.container
    if (!w || !h) return
    this.renderer.setSize(w, h, false)
    this.camera.aspect = w / h
    this.camera.updateProjectionMatrix()
  }

  // --- Aufbau -------------------------------------------------------------------------------

  load(data) {
    this.clear()
    this.data = data
    const room = data.room
    this.size = { w: room.width_cm * CM, d: room.depth_cm * CM }
    this.buildFloor()
    for (const rack of data.racks) this.buildRack(rack)
    this.buildCables()
    this.applyColors()
    this.setCamera('iso')
  }

  clear() {
    this.root.traverse((o) => {
      o.geometry?.dispose()
      for (const m of [].concat(o.material || [])) {
        m.map?.dispose()
        m.dispose()
      }
    })
    this.root.clear()
    this.pickables = []
    this.cableMeshes = []
    this.deviceMeshes = []
    this.rackGroups = {}
  }

  buildFloor() {
    const { w, d } = this.size
    const floor = new THREE.Mesh(new THREE.PlaneGeometry(w, d), new THREE.MeshStandardMaterial({ color: '#111827', roughness: 0.95 }))
    floor.rotation.x = -Math.PI / 2
    floor.position.set(w / 2, 0, -d / 2)
    this.root.add(floor)
    const grid = new THREE.GridHelper(Math.max(w, d), Math.ceil(Math.max(w, d) / 0.6), '#1f2937', '#1f2937')
    grid.scale.set(w / Math.max(w, d), 1, d / Math.max(w, d))
    grid.position.set(w / 2, 0.001, -d / 2)
    this.root.add(grid)
    // Raumkante und Markierung „vorn“
    const edge = new THREE.LineSegments(new THREE.EdgesGeometry(new THREE.BoxGeometry(w, 0.001, d)), new THREE.LineBasicMaterial({ color: '#334155' }))
    edge.position.set(w / 2, 0.002, -d / 2)
    this.root.add(edge)
    const front = new THREE.Mesh(new THREE.PlaneGeometry(0.9, 0.12), new THREE.MeshBasicMaterial({ map: textTexture('▼ vorn', { width: 256, height: 34, font: 'bold 24px sans-serif', color: '#64748b' }), transparent: true }))
    front.rotation.x = -Math.PI / 2
    front.position.set(w / 2, 0.003, 0.12)
    this.root.add(front)
  }

  buildRack(rack) {
    const w = rack.width_cm * CM
    const d = rack.depth_cm * CM
    const h = rack.height_cm * CM
    const group = new THREE.Group()
    // Drehung um die Mitte der Grundfläche
    group.position.set(rack.x_cm * CM + w / 2, 0, -(rack.y_cm * CM + d / 2))
    group.rotation.y = -THREE.MathUtils.degToRad(rack.rotation || 0)
    group.userData = { rack }
    this.root.add(group)
    this.rackGroups[rack.id] = group

    const frameMat = new THREE.MeshStandardMaterial({ color: '#1f2937', metalness: 0.4, roughness: 0.6 })
    const post = new THREE.BoxGeometry(0.03, h, 0.03)
    for (const [x, z] of [[-1, -1], [1, -1], [-1, 1], [1, 1]]) {
      const m = new THREE.Mesh(post, frameMat)
      m.position.set((x * (w - 0.03)) / 2, h / 2, (z * (d - 0.03)) / 2)
      group.add(m)
    }
    for (const y of [0.01, h - 0.01]) {
      const plate = new THREE.Mesh(new THREE.BoxGeometry(w, 0.02, d), frameMat)
      plate.position.y = y
      group.add(plate)
    }
    // Seitenwände durchscheinend, Farbe je nach Auslastung (applyColors)
    const sideMat = new THREE.MeshStandardMaterial({ color: '#475569', transparent: true, opacity: 0.12, side: THREE.DoubleSide, depthWrite: false })
    for (const x of [-1, 1]) {
      const side = new THREE.Mesh(new THREE.PlaneGeometry(d, h), sideMat)
      side.rotation.y = Math.PI / 2
      side.position.set((x * w) / 2, h / 2, 0)
      group.add(side)
    }
    group.userData.sideMat = sideMat
    // Schienen vorn
    const railMat = new THREE.MeshStandardMaterial({ color: '#334155' })
    for (const x of [-1, 1]) {
      const rail = new THREE.Mesh(new THREE.BoxGeometry(0.015, h - 0.04, 0.01), railMat)
      rail.position.set((x * (RAIL_WIDTH + 0.015)) / 2, h / 2, d / 2 - 0.06)
      group.add(rail)
    }
    // Name über dem Rack
    const label = new THREE.Sprite(new THREE.SpriteMaterial({ map: textTexture(rack.name, { width: 512, height: 72, background: 'rgba(15,23,42,0.85)', font: 'bold 40px sans-serif' }), depthTest: false }))
    label.scale.set(0.6, 0.085, 1)
    label.position.set(0, h + 0.12, 0)
    label.renderOrder = 10
    group.add(label)

    for (const device of rack.devices) this.buildDevice(group, rack, device)
  }

  buildDevice(group, rack, device) {
    const d = rack.depth_cm * CM
    const units = device.rack_units || 1
    const height = units * HE - 0.002
    const depth = Math.min(d - 0.12, (DEPTH_BY_TYPE[device.type] || 40) * CM)
    const geometry = new THREE.BoxGeometry(RAIL_WIDTH, height, depth)
    const base = new THREE.MeshStandardMaterial({ color: '#475569', roughness: 0.55, metalness: 0.2 })
    // Frontblende: Name auf Gerätefarbe, die Textur wird bei jeder Umfärbung neu gezeichnet (applyColors)
    const front = new THREE.MeshStandardMaterial({ color: '#ffffff', roughness: 0.6 })
    // Reihenfolge der Seiten: +x, −x, +y, −y, +z (Front), −z
    const mesh = new THREE.Mesh(geometry, [base, base, base, base, front, base])
    const bottom = 0.03 + (device.rack_position - 1) * HE
    mesh.position.set(0, bottom + height / 2, d / 2 - 0.065 - depth / 2)
    mesh.userData = { kind: 'device', device, rack, base, front, depth }
    group.add(mesh)
    this.pickables.push(mesh)
    this.deviceMeshes.push(mesh)
  }

  /** Anschlusspunkt eines Ports an der Gerätefront (Weltkoordinaten) und Richtung „nach vorn“ */
  anchor(end) {
    const mesh = this.deviceMeshes.find((m) => m.userData.device.id === end.device_id)
    if (!mesh) return null
    const { rack, depth } = mesh.userData
    const n = Number(String(end.port).match(/(\d+)\D*$/)?.[1] ?? 1)
    const x = (((n - 1) % 24) / 23 - 0.5) * (RAIL_WIDTH - 0.06)
    const local = new THREE.Vector3(x, 0, depth / 2 + 0.004).add(mesh.position)
    const group = this.rackGroups[rack.id]
    const world = group.localToWorld(local.clone())
    const forward = new THREE.Vector3(0, 0, 1).applyQuaternion(group.quaternion)
    return { world, forward, group }
  }

  buildCables() {
    const trayY = Math.max(0, ...this.data.racks.map((r) => r.height_cm * CM)) + 0.15
    for (const cable of this.data.cables) {
      const a = cable.a && this.anchor(cable.a)
      const b = cable.b && this.anchor(cable.b)
      if (!a && !b) continue
      let points
      if (a && b && cable.a.rack_id === cable.b.rack_id) {
        // Im Rack: Bogen vor der Front
        const bulge = 0.08 + Math.abs(a.world.y - b.world.y) * 0.25
        const curve = new THREE.CubicBezierCurve3(a.world, a.world.clone().addScaledVector(a.forward, bulge), b.world.clone().addScaledVector(b.forward, bulge), b.world)
        points = curve.getPoints(24)
      } else if (a && b) {
        // Zwischen Racks: nach vorn, hoch zur Kabeltrasse, rüber, runter
        const aOut = a.world.clone().addScaledVector(a.forward, 0.08)
        const bOut = b.world.clone().addScaledVector(b.forward, 0.08)
        points = new THREE.CatmullRomCurve3([a.world, aOut, new THREE.Vector3(aOut.x, trayY, aOut.z), new THREE.Vector3(bOut.x, trayY, bOut.z), bOut, b.world], false, 'centripetal', 0.2).getPoints(64)
      } else {
        // Gegenstelle außerhalb: nach vorn und hoch aus der Szene
        const p = a || b
        const out = p.world.clone().addScaledVector(p.forward, 0.08)
        points = new THREE.CatmullRomCurve3([p.world, out, new THREE.Vector3(out.x, trayY + 0.25, out.z)], false, 'centripetal', 0.3).getPoints(24)
      }
      const geometry = new THREE.TubeGeometry(new THREE.CatmullRomCurve3(points), Math.max(16, points.length), CABLE_RADIUS[cable.medium] || CABLE_RADIUS.copper, 6, false)
      const color = cable.drift ? '#e879f9' : MEDIUM_COLORS[cable.medium] || MEDIUM_COLORS.copper
      const material = new THREE.MeshStandardMaterial({ color, roughness: 0.5, transparent: cable.planned, opacity: cable.planned ? 0.35 : 1 })
      const mesh = new THREE.Mesh(geometry, material)
      mesh.userData = { kind: 'cable', cable }
      this.root.add(mesh)
      this.cableMeshes.push(mesh)
      this.pickables.push(mesh)
    }
    this.applyFilter()
  }

  // --- Darstellung ---------------------------------------------------------------------------

  setOptions(options) {
    Object.assign(this.options, options)
    this.applyFilter()
    this.applyColors()
  }

  applyFilter() {
    for (const m of this.cableMeshes) {
      const c = m.userData.cable
      m.visible = this.options.media[c.medium] !== false && (this.options.planned || !c.planned)
    }
  }

  applyColors() {
    const mode = this.options.colorBy
    const maxPower = Math.max(1, ...this.deviceMeshes.map((m) => m.userData.device.power_w || 0))
    const maxWeight = Math.max(1, ...this.deviceMeshes.map((m) => m.userData.device.weight_kg || 0))
    for (const m of this.deviceMeshes) {
      const dev = m.userData.device
      let color
      if (mode === 'weight') color = dev.weight_kg ? heat(dev.weight_kg / maxWeight) : new THREE.Color('#374151')
      else if (mode === 'power') {
        const phases = dev.phases || []
        color = new THREE.Color(phases.length > 1 ? PHASE_COLORS.multi : PHASE_COLORS[phases[0]] || PHASE_COLORS.none)
        if (dev.power_w) color.lerp(new THREE.Color('#ffffff'), 0.25 * (1 - dev.power_w / maxPower))
      } else color = new THREE.Color(TYPE_COLORS[dev.type] || '#475569')
      m.userData.base.color.copy(color)
      const hex = `#${color.getHexString()}`
      if (m.userData.frontColor !== hex) {
        const units = dev.rack_units || 1
        m.userData.front.map?.dispose()
        m.userData.front.map = textTexture(dev.name, { width: 512, height: Math.max(48, Math.min(128, 48 * units)), background: hex, font: `bold ${units > 1 ? 40 : 30}px sans-serif` })
        m.userData.front.needsUpdate = true
        m.userData.frontColor = hex
      }
    }
    // Rackwände: Traglast (Gewicht) bzw. Leistungsanteil
    for (const g of Object.values(this.rackGroups)) {
      const r = g.userData.rack
      const mat = g.userData.sideMat
      if (mode === 'weight' && r.max_load_kg) {
        mat.color.copy(heat(r.load_kg / r.max_load_kg))
        mat.opacity = 0.3
      } else {
        mat.color.set('#475569')
        mat.opacity = 0.12
      }
    }
  }

  highlight(id) {
    for (const m of this.deviceMeshes) m.userData.base.emissive?.set(m.userData.device.id === id ? '#1e3a8a' : '#000000')
  }

  // --- Kamera --------------------------------------------------------------------------------

  setCamera(preset, rackId = null) {
    const group = rackId && this.rackGroups[rackId]
    let target, span
    if (group) {
      const r = group.userData.rack
      target = new THREE.Vector3(group.position.x, (r.height_cm * CM) / 2, group.position.z)
      span = Math.max(r.height_cm, r.width_cm * 2) * CM * 1.3
    } else {
      const box = new THREE.Box3()
      for (const g of Object.values(this.rackGroups)) box.expandByObject(g)
      if (box.isEmpty()) box.set(new THREE.Vector3(0, 0, -this.size.d), new THREE.Vector3(this.size.w, 1, 0))
      target = box.getCenter(new THREE.Vector3())
      const s = box.getSize(new THREE.Vector3())
      span = Math.max(s.x, s.y, s.z, 1.5) * 1.25
    }
    // forward: Blickrichtung der Rackfront (zur Kamera hin), right: rechts aus Sicht des Betrachters
    const forward = group ? new THREE.Vector3(0, 0, 1).applyQuaternion(group.quaternion) : new THREE.Vector3(0, 0, 1)
    const right = new THREE.Vector3(forward.z, 0, -forward.x)
    const dist = span / (2 * Math.tan(THREE.MathUtils.degToRad(this.camera.fov / 2)))
    const offsets = {
      iso: forward.clone().multiplyScalar(0.75).addScaledVector(right, -0.55).add(new THREE.Vector3(0, 0.55, 0)),
      front: forward.clone().add(new THREE.Vector3(0, 0.08, 0)),
      side: right.clone().add(new THREE.Vector3(0, 0.08, 0)),
      top: new THREE.Vector3(0, 1, 0).addScaledVector(forward, 0.001),
    }
    const dir = (offsets[preset] || offsets.iso).normalize()
    this.camera.position.copy(target).addScaledVector(dir, dist * 1.05)
    this.controls.target.copy(target)
    this.controls.update()
  }

  // --- Interaktion ---------------------------------------------------------------------------

  pick(event) {
    const rect = this.renderer.domElement.getBoundingClientRect()
    const pointer = new THREE.Vector2(((event.clientX - rect.left) / rect.width) * 2 - 1, -((event.clientY - rect.top) / rect.height) * 2 + 1)
    this.raycaster.setFromCamera(pointer, this.camera)
    const hit = this.raycaster.intersectObjects(this.pickables.filter((m) => m.visible), false)[0]
    return hit ? hit.object.userData : null
  }

  snapshot() {
    return this.renderer.domElement.toDataURL('image/png')
  }

  destroy() {
    cancelAnimationFrame(this.frame)
    this.resizeObserver.disconnect()
    this.clear()
    this.controls.dispose()
    this.renderer.dispose()
    this.renderer.domElement.remove()
  }
}
