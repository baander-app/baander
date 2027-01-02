// Built from ui/book-view by `yarn build`. Do not edit.
"use strict";
(() => {
  // src/book.ts
  var isFixed = (section) => section.fixedSize !== null;
  var isWide = ({ fixedSize }) => fixedSize !== null && fixedSize.width > fixedSize.height;
  function pairs(sections, rightToLeft) {
    const first = rightToLeft ? "right" : "left";
    const second = rightToLeft ? "left" : "right";
    const spreads = [];
    let waiting2 = null;
    let expected = second;
    const finish = () => {
      if (waiting2) spreads.push([waiting2]);
      waiting2 = null;
    };
    for (const section of sections) {
      if (!isFixed(section)) {
        finish();
        spreads.push([section]);
        expected = first;
        continue;
      }
      const side = section.side ?? (isWide(section) ? "center" : expected);
      if (side === "center") {
        finish();
        spreads.push([section]);
        expected = first;
      } else if (side === second) {
        spreads.push(waiting2 ? rightToLeft ? [section, waiting2] : [waiting2, section] : [section]);
        waiting2 = null;
        expected = first;
      } else {
        finish();
        waiting2 = section;
        expected = second;
      }
    }
    finish();
    return spreads;
  }
  function isBehind(one, other) {
    return one.section > other.section || one.section === other.section && one.character > other.character;
  }
  var Book = class {
    sections;
    chapters;
    rightToLeft;
    /** The characters before each section, by its number, as the server counts the progress. */
    before = /* @__PURE__ */ new Map();
    total;
    constructor(sections, chapters, rightToLeft) {
      this.sections = sections;
      this.chapters = chapters;
      this.rightToLeft = rightToLeft;
      let total = 0;
      for (const section of sections) {
        this.before.set(section.number, total);
        if (section.linear) total += section.length;
      }
      this.total = Math.max(1, total);
    }
    section(number) {
      return this.sections.find((section) => section.number === number) ?? null;
    }
    /** The sections that turning leads through. A section that only a link leads to stands alone. */
    spreads(shown) {
      const linear = this.sections.filter((section) => section.linear);
      return shown === 1 ? linear.map((section) => [section]) : pairs(linear, this.rightToLeft);
    }
    /** The section that turning leads to from another one, or null at the end of the book. */
    beside(number, step) {
      const linear = this.sections.filter((section) => section.linear);
      return (step === 1 ? linear.find((section) => section.number > number) : linear.findLast((section) => section.number < number)) ?? null;
    }
    shareOf({ section: number, character }) {
      const section = this.section(number);
      if (!section) return 0;
      const inside = section.linear ? Math.min(character, section.length) : 0;
      return ((this.before.get(number) ?? 0) + inside) / this.total;
    }
    placeAt(share2) {
      const characters = Math.max(0, Math.min(share2, 1)) * this.total;
      const linear = this.sections.filter((section2) => section2.linear);
      const section = share2 > 0 ? linear.findLast(({ number }) => (this.before.get(number) ?? 0) <= characters) ?? this.sections[0] : linear[0] ?? this.sections[0];
      const inside = Math.floor(characters - (this.before.get(section.number) ?? 0));
      return { section: section.number, character: Math.min(inside, Math.max(0, section.length - 1)) };
    }
    /** The index of the chapter that a place lies in. */
    chapterAt({ section, character }) {
      let found = null;
      for (const [index, { place }] of this.chapters.entries()) {
        if (!place || isBehind(place, { section, character })) continue;
        if (!found || !isBehind(found.place, place)) found = { index, place };
      }
      return found?.index ?? null;
    }
    /** The name of a section's chapter, for the frame. */
    titleOf(section, otherwise) {
      const index = this.chapterAt({ section: section.number, character: 0 });
      return index === null ? otherwise : this.chapters[index].title;
    }
  };

  // src/edge.ts
  var SHARE = 0.125;
  var LEAST = 48;
  function edgeWidth(width, pagesSideBySide) {
    return Math.max(LEAST, width / pagesSideBySide * SHARE);
  }

  // src/geometry.ts
  function clamp(value, low, high) {
    return Math.max(low, Math.min(value, high));
  }
  function boxOf({ left, top, width, height }) {
    return { left, top, width, height };
  }
  function moved({ left, top, width, height }, { x, y }) {
    return { left: left + x, top: top + y, width, height };
  }
  function scaled({ left, top, width, height }, scale) {
    return { left: left * scale, top: top * scale, width: width * scale, height: height * scale };
  }
  function around(boxes) {
    const left = Math.min(...boxes.map((box) => box.left));
    const top = Math.min(...boxes.map((box) => box.top));
    const right = Math.max(...boxes.map((box) => box.left + box.width));
    const bottom = Math.max(...boxes.map((box) => box.top + box.height));
    return { left, top, width: right - left, height: bottom - top };
  }
  function middleOf({ left, top, width, height }) {
    return { x: left + width / 2, y: top + height / 2 };
  }
  function overlaps(one, other) {
    return one.left < other.left + other.width && other.left < one.left + one.width && one.top < other.top + other.height && other.top < one.top + one.height;
  }
  function distanceTo({ left, top, width, height }, { x, y }) {
    return {
      x: Math.max(left - x, 0, x - left - width),
      y: Math.max(top - y, 0, y - top - height)
    };
  }
  var SAME_LINE = 0.6;
  var SAME_SIZE = 1.9;
  function standInLine(line, next, isVertical) {
    const [start, size, nextStart, nextSize] = isVertical ? [line.left, line.width, next.left, next.width] : [line.top, line.height, next.top, next.height];
    const shared = Math.min(start + size, nextStart + nextSize) - Math.max(start, nextStart);
    const smaller = Math.min(size, nextSize);
    return shared >= smaller * SAME_LINE && Math.max(size, nextSize) <= smaller * SAME_SIZE;
  }
  function linesOf(boxes, isVertical, pageOf) {
    const lines = [];
    for (const box of boxes) {
      const line = lines.at(-1);
      if (line && pageOf(line) === pageOf(box) && standInLine(line, box, isVertical)) {
        lines[lines.length - 1] = around([line, box]);
      } else {
        lines.push(boxOf(box));
      }
    }
    return lines;
  }

  // src/enlarging.ts
  var LARGEST = 4;
  var LEAVES_BELOW = 1.05;
  var MOVE_MS = 120;
  var WHOLE = { zoom: 1, x: 0, y: 0 };
  var Enlarging = class {
    /** What is enlarged, or null while the pages have their own size. */
    part = null;
    view = WHOLE;
    /** The view that two fingers began with. */
    begun = WHOLE;
    host;
    onChange;
    constructor(host, onChange) {
      this.host = host;
      this.onChange = onChange;
      host.stage.style.transformOrigin = "0 0";
    }
    /** Brings a box of the pages into the middle, so many times as large. */
    show(part, box, zoom) {
      const { width, height } = this.host.size;
      const middle = middleOf(box);
      this.set({ zoom, x: width / 2 - middle.x * zoom, y: height / 2 - middle.y * zoom }, true);
      this.change(part);
    }
    move({ x, y }) {
      this.set({ ...this.view, x: this.view.x + x, y: this.view.y + y });
    }
    beginPinch() {
      this.begun = this.view;
    }
    /** What lay under `from` when the fingers came down lies under `to`, larger by `factor`. */
    pinch(part, factor, from, to) {
      const { zoom: former, x, y } = this.begun;
      const zoom = clamp(former * factor, 1, LARGEST);
      this.set({ zoom, x: to.x - (from.x - x) * zoom / former, y: to.y - (from.y - y) * zoom / former });
      if (zoom > 1) this.change(this.part ?? part);
    }
    endPinch() {
      if (this.part && this.view.zoom < LEAVES_BELOW) this.end();
    }
    /** @param isQuick for a turn, which has a movement of its own */
    end(isQuick = false) {
      if (this.view === WHOLE && !this.part) return;
      this.set(WHOLE, !isQuick);
      this.change(null);
    }
    change(part) {
      if (this.part === part) return;
      this.part = part;
      this.onChange(part);
    }
    /** The pages always fill the view. */
    set({ zoom, x, y }, moves = false) {
      const { stage, size: { width, height }, isStill } = this.host;
      this.view = zoom === 1 ? WHOLE : { zoom, x: clamp(x, width * (1 - zoom), 0), y: clamp(y, height * (1 - zoom), 0) };
      stage.style.transition = moves && !isStill ? `transform ${MOVE_MS}ms ease-out` : "none";
      stage.style.transform = this.view === WHOLE ? "" : `translate(${this.view.x}px, ${this.view.y}px) scale(${zoom})`;
    }
  };

  // src/wheel-turns.ts
  var TURN = 40;
  var REST_MS = 140;
  var NOTCH = 100;
  var NOTCH_MS = 30;
  var LINE_PX = 16;
  var WheelTurns = class {
    sum = 0;
    last = 0;
    hasTurned = false;
    /** The step that an event completes, or null. Sideways it follows the way that the pages go. */
    stepOf({ deltaX, deltaY, deltaMode, timeStamp }, rightToLeft) {
      const isSideways = Math.abs(deltaX) > Math.abs(deltaY);
      const unit = deltaMode === 1 ? LINE_PX : 1;
      const delta = (isSideways ? deltaX * (rightToLeft ? -1 : 1) : deltaY) * unit;
      const pause = timeStamp - this.last;
      if (pause > REST_MS || Math.sign(delta) !== Math.sign(this.sum)) {
        this.sum = 0;
        this.hasTurned = false;
      }
      this.sum += delta;
      this.last = timeStamp;
      const isNotch = Math.abs(delta) >= NOTCH && pause > NOTCH_MS;
      if (this.hasTurned && !isNotch || Math.abs(this.sum) < TURN) return null;
      this.sum = Math.sign(delta);
      this.hasTurned = true;
      return delta > 0 ? 1 : -1;
    }
  };

  // src/hands.ts
  var DRAG_FROM = 10;
  var SELECT_FROM = 4;
  var DOUBLE_CLICK_MS = 400;
  var DOUBLE_TAP_MS = 300;
  var DOUBLE_TAP_REACH = 24;
  var WHEEL_DOUBLES = 240;
  var LONG_PRESS_MS = 500;
  var TURN_SHARE = 0.2;
  var FLICK_SPEED = 0.3;
  var FLICK_WINDOW_MS = 80;
  var distance = (one, other) => Math.hypot(one.x - other.x, one.y - other.y);
  var Hands = class {
    element;
    tasks;
    gesture = { kind: "none" };
    pointer = null;
    /** Where the pointer is that began the gesture. */
    at = { x: 0, y: 0 };
    /** The last click or tap, until a second one has followed. */
    pressedLast = null;
    resting;
    hovering = 0;
    /** When a press led back from what was enlarged. */
    leftAt = null;
    wheel = new WheelTurns();
    listening = new AbortController();
    constructor(element2, tasks) {
      this.element = element2;
      this.tasks = tasks;
      const options = { signal: this.listening.signal };
      element2.addEventListener("pointerdown", (event) => this.down(event), options);
      element2.addEventListener("pointermove", (event) => this.move(event), options);
      element2.addEventListener("pointerup", (event) => this.up(event, true), options);
      element2.addEventListener("pointercancel", (event) => this.up(event, false), options);
      element2.addEventListener("wheel", (event) => this.turnWheel(event), { ...options, passive: false });
      element2.addEventListener("touchmove", (event) => {
        if (this.holdsPages) event.preventDefault();
      }, { ...options, passive: false });
      element2.addEventListener("contextmenu", (event) => {
        if (this.pointer !== null) event.preventDefault();
      }, options);
    }
    /** Whether the browser must not scroll under the finger. */
    get holdsPages() {
      return ["select", "handle", "pan", "pinch"].includes(this.gesture.kind);
    }
    pointOf(event) {
      const box = this.element.getBoundingClientRect();
      return { x: event.clientX - box.left, y: event.clientY - box.top };
    }
    down(event) {
      if (event.button !== 0) return;
      const at2 = this.pointOf(event);
      const hand = event.pointerType === "mouse" ? "mouse" : "finger";
      if (this.pointer !== null) return this.addFinger(event.pointerId, at2);
      this.pointer = event.pointerId;
      this.at = at2;
      const line = this.tasks.takeHandle(at2);
      if (line) {
        this.element.setPointerCapture(event.pointerId);
        this.gesture = { kind: "handle", grip: { x: at2.x - line.x, y: at2.y - line.y } };
        return;
      }
      this.gesture = { kind: "press", start: at2, hand };
      if (hand === "mouse" || this.tasks.swipes) this.element.setPointerCapture(event.pointerId);
      if (hand === "finger") this.resting = setTimeout(() => this.rest(at2), LONG_PRESS_MS);
    }
    addFinger(id, at2) {
      this.stop();
      const middle = { x: (this.at.x + at2.x) / 2, y: (this.at.y + at2.y) / 2 };
      if (!this.tasks.beginPinch(middle)) return;
      this.element.setPointerCapture(id);
      this.gesture = { kind: "pinch", others: /* @__PURE__ */ new Map([[id, at2]]), distance: Math.max(1, distance(this.at, at2)), middle };
    }
    pinch(gesture) {
      const [other] = gesture.others.values();
      const middle = { x: (this.at.x + other.x) / 2, y: (this.at.y + other.y) / 2 };
      this.tasks.pinch(distance(this.at, other) / gesture.distance, gesture.middle, middle);
    }
    rest(at2) {
      if (this.gesture.kind !== "press" || this.tasks.isEnlarged) return;
      this.gesture = { kind: this.tasks.beginSelection(at2, "finger") ? "select" : "none" };
    }
    move(event) {
      const at2 = this.pointOf(event);
      if (this.gesture.kind === "pinch") {
        if (event.pointerId === this.pointer) this.at = at2;
        else if (this.gesture.others.has(event.pointerId)) this.gesture = { ...this.gesture, others: /* @__PURE__ */ new Map([[event.pointerId, at2]]) };
        return this.pinch(this.gesture);
      }
      if (event.pointerId !== this.pointer) {
        if (event.pointerType === "mouse" && this.pointer === null) this.hover(at2);
        return;
      }
      this.at = at2;
      if (this.gesture.kind === "press") this.gesture = this.begin(this.gesture, at2);
      const { gesture } = this;
      if (gesture.kind === "pan") {
        this.tasks.pan({ x: at2.x - gesture.last.x, y: at2.y - gesture.last.y });
        this.gesture = { kind: "pan", last: at2 };
      } else if (gesture.kind === "select") {
        this.tasks.extendSelection(at2);
      } else if (gesture.kind === "handle") {
        this.tasks.moveHandle({ x: at2.x - gesture.grip.x, y: at2.y - gesture.grip.y });
      } else if (gesture.kind === "swipe") {
        const time = event.timeStamp;
        const trail = [...gesture.trail.filter((moment) => time - moment.time < FLICK_WINDOW_MS), { at: at2, time }];
        this.gesture = { ...gesture, trail };
        this.tasks.drag(at2.x - gesture.start.x);
      }
    }
    /** What a press becomes once the hand has moved. */
    begin(press, at2) {
      const way = distance(press.start, at2);
      if (this.tasks.isEnlarged) {
        clearTimeout(this.resting);
        return way <= SELECT_FROM ? press : { kind: "pan", last: press.start };
      }
      if (press.hand === "mouse") {
        if (way <= SELECT_FROM) return press;
        return { kind: this.tasks.beginSelection(press.start, "mouse") ? "select" : "none" };
      }
      if (way <= DRAG_FROM) return press;
      clearTimeout(this.resting);
      const isSideways = Math.abs(at2.x - press.start.x) > Math.abs(at2.y - press.start.y);
      return isSideways && this.tasks.swipes ? { kind: "swipe", start: press.start, trail: [] } : { kind: "none" };
    }
    hover(at2) {
      cancelAnimationFrame(this.hovering);
      this.hovering = requestAnimationFrame(() => this.tasks.hover(at2));
    }
    up(event, isDone) {
      if (this.gesture.kind === "pinch" && this.gesture.others.has(event.pointerId)) {
        this.gesture = { kind: "none" };
        return this.tasks.endPinch();
      }
      if (event.pointerId !== this.pointer) return;
      const { gesture } = this;
      const at2 = this.pointOf(event);
      this.pointer = null;
      this.gesture = { kind: "none" };
      clearTimeout(this.resting);
      if (gesture.kind === "press") {
        if (isDone) this.pressed(at2, gesture.hand, event.timeStamp);
      } else if (gesture.kind === "pinch") {
        this.tasks.endPinch();
      } else if (gesture.kind === "swipe") {
        this.tasks.release(isDone && this.turns(gesture, at2, event.timeStamp));
      } else if (gesture.kind === "select" || gesture.kind === "handle") {
        this.tasks.endSelection();
      }
    }
    pressed(at2, hand, time) {
      if (this.leftAt !== null && time - this.leftAt < DOUBLE_TAP_MS) return;
      if (this.tasks.isEnlarged) {
        this.leftAt = time;
        this.pressedLast = null;
        return this.tasks.press(at2, hand);
      }
      this.leftAt = null;
      const last = this.pressedLast;
      const [within, reach] = hand === "mouse" ? [DOUBLE_CLICK_MS, SELECT_FROM] : [DOUBLE_TAP_MS, DOUBLE_TAP_REACH];
      const isSecond = last?.hand === hand && time - last.time < within && distance(last.at, at2) <= reach;
      this.pressedLast = isSecond ? null : { at: at2, time, hand };
      if (isSecond) this.tasks.doublePress(at2, hand);
      else this.tasks.press(at2, hand);
    }
    /** Whether a swipe is far or quick enough, and still goes the way that it went. */
    turns({ start, trail }, at2, time) {
      const way = at2.x - start.x;
      const [first] = trail;
      const speed = first && time > first.time ? (at2.x - first.at.x) / (time - first.time) : 0;
      if (Math.abs(speed) > FLICK_SPEED) return Math.sign(speed) === Math.sign(way);
      return Math.abs(way) > this.tasks.width * TURN_SHARE;
    }
    stop() {
      const { gesture } = this;
      this.gesture = { kind: "none" };
      clearTimeout(this.resting);
      if (gesture.kind === "swipe") this.tasks.release(false);
      else if (gesture.kind === "select" || gesture.kind === "handle") this.tasks.endSelection();
    }
    turnWheel(event) {
      if (event.ctrlKey) return this.zoomWheel(event);
      if (this.tasks.isEnlarged) {
        event.preventDefault();
        return this.tasks.pan({ x: -event.deltaX, y: -event.deltaY });
      }
      if (!this.tasks.swipes) return;
      event.preventDefault();
      const step = this.wheel.stepOf(event, this.tasks.rightToLeft);
      if (step !== null) this.tasks.turn(step);
    }
    zoomWheel(event) {
      const at2 = this.pointOf(event);
      if (!this.tasks.beginPinch(at2)) return;
      event.preventDefault();
      this.tasks.pinch(2 ** (-event.deltaY / WHEEL_DOUBLES), at2, at2);
      if (event.deltaY > 0) this.tasks.endPinch();
    }
    dispose() {
      this.listening.abort();
      clearTimeout(this.resting);
      cancelAnimationFrame(this.hovering);
    }
  };

  // ../design-tokens/tokens/reader.json
  var reader_default = {
    paper: {
      warm: { multiply: "#f6e6c8" },
      dimmed: { multiply: "#adadad" },
      inverted: {
        matrix: [
          [0.574, -1.43, -0.144, 1],
          [-0.426, -0.43, -0.144, 1],
          [-0.426, -1.43, 0.856, 1]
        ]
      }
    },
    marks: {
      light: {
        yellow: { fill: "#ffd00066", line: "#b07c00" },
        green: { fill: "#4ccf6a66", line: "#23893c" },
        blue: { fill: "#4fa6ff66", line: "#2a78d8" },
        pink: { fill: "#ff6fb066", line: "#d43a85" },
        find: "#d9480f",
        edge: "#ffffff",
        selection: "#1f5fe04d",
        cursor: "#1f5fe0"
      },
      inverted: {
        yellow: { fill: "#e0b40066", line: "#c08c00" },
        green: { fill: "#2fae5266", line: "#2f9e4f" },
        blue: { fill: "#3b8cff66", line: "#3f8af0" },
        pink: { fill: "#e0559c66", line: "#e0559c" },
        find: "#f06a1a",
        edge: "#000000",
        selection: "#5b97f573",
        cursor: "#5b97f5"
      }
    }
  };

  // src/publisher-rules.ts
  var LENGTH = /\d(?:px|r?em|ex|ch|cm|mm|in|pt|pc|q)\b/i;
  var NO_SIZE = /^(?:0(?:\.0+)?[a-z]*|1px)$/i;
  var KEEPS_HEIGHT = "img, svg, svg *, math, math *, hr, br, table, thead, tbody, tfoot, tr, td, th, col, video, canvas, object";
  var BREAK = /^(?:always|page|left|right|recto|verso)$/;
  var SOLID = /^inline-|grid|table/;
  var JUSTIFIED = "--book-justified";
  function hasStyle(rule) {
    return "selectorText" in rule && "style" in rule;
  }
  function hasRules(rule) {
    return "cssRules" in rule && "insertRule" in rule;
  }
  function change(style, property, value, like = property) {
    style.setProperty(property, value, style.getPropertyPriority(like));
  }
  function changeStyle(style) {
    if (style.textAlign === "justify") change(style, "text-align", `var(${JUSTIFIED}, justify)`);
    if (NO_SIZE.test(style.height) || NO_SIZE.test(style.width) || style.clip) return;
    if (/fixed|sticky/.test(style.position)) change(style, "position", "static");
    if (/auto|scroll|hidden|clip/.test(style.overflow || style.overflowX + style.overflowY)) {
      change(style, "overflow", "visible", style.overflow ? "overflow" : style.overflowX ? "overflow-x" : "overflow-y");
    }
    if (style.columnCount || style.columnWidth) change(style, "columns", "auto", "column-count");
    if (/^(?:nowrap|pre)$/.test(style.whiteSpace)) {
      change(style, "white-space", style.whiteSpace === "pre" ? "pre-wrap" : "normal");
    }
    if (LENGTH.test(style.width) && !style.maxWidth) change(style, "max-width", "100%", "width");
    if (LENGTH.test(style.minWidth)) change(style, "min-width", `min(100%, ${style.minWidth})`);
  }
  function freedHeight(style) {
    const { height, maxHeight } = style;
    if (NO_SIZE.test(height) || NO_SIZE.test(maxHeight)) return null;
    const important = (property) => style.getPropertyPriority(property) ? " !important" : "";
    const parts = [
      LENGTH.test(height) || height.includes("var(") ? `height: auto${important("height")}; min-height: ${height}${important("height")}` : "",
      // A box as high as the page stands on one of its own.
      height.includes("var(") ? "break-inside: avoid" : "",
      LENGTH.test(maxHeight) || maxHeight.includes("var(") ? `max-height: none${important("max-height")}` : ""
    ].filter((part) => part !== "");
    return parts.length > 0 ? parts.join("; ") : null;
  }
  function changeMedia(rule) {
    if (!("media" in rule)) return;
    const media = rule.media;
    const changed = media.mediaText.replace(/\(\s*prefers-color-scheme\s*:\s*dark\s*\)/gi, "(max-width: 0px)").replace(/\(\s*prefers-color-scheme\s*:\s*light\s*\)/gi, "(min-width: 0px)");
    if (changed !== media.mediaText) media.mediaText = changed;
  }
  function changeRules(holder, traits) {
    for (let index = 0; index < holder.cssRules.length; index++) {
      const rule = holder.cssRules[index];
      changeMedia(rule);
      if (hasRules(rule) && rule.cssRules.length > 0) changeRules(rule, traits);
      if (!hasStyle(rule)) continue;
      traits.hasSolid ||= SOLID.test(rule.style.display);
      traits.hasBreaks ||= isBreak(rule.style.breakBefore) || isBreak(rule.style.breakAfter);
      if (isPlaced(rule.style)) traits.placed.push(rule.selectorText);
      changeStyle(rule.style);
      const height = freedHeight(rule.style);
      if (!height) continue;
      try {
        holder.insertRule(`:is(${rule.selectorText}):where(:not(${KEEPS_HEIGHT})) { ${height} }`, index + 1);
        index++;
      } catch {
      }
    }
  }
  var isBreak = (value) => BREAK.test(value);
  function isPlaced({ position, top, bottom }) {
    return position === "absolute" && /^(?:auto)?$/.test(top) && /^(?:auto)?$/.test(bottom);
  }
  var CHILD_OF_BODY = /(^|[\s,(])(body(?:[.#:[][^\s>+~,]*)?)\s*>\s*/gi;
  function reachInto(document2, box) {
    const change2 = (holder) => {
      for (const rule of holder.cssRules) {
        if (hasRules(rule)) change2(rule);
        if (!hasStyle(rule)) continue;
        const selector = rule.selectorText.replace(CHILD_OF_BODY, `$1$2 > :where(${box}) > `);
        if (selector !== rule.selectorText) rule.selectorText = selector;
      }
    };
    for (const sheet of document2.styleSheets) {
      try {
        change2(sheet);
      } catch {
      }
    }
  }
  function freePages(document2) {
    const traits = { hasSolid: false, hasBreaks: false, placed: [] };
    for (const sheet of document2.styleSheets) {
      try {
        changeRules(sheet, traits);
      } catch {
      }
    }
    for (const element2 of document2.querySelectorAll("[style]")) {
      if (!("style" in element2)) continue;
      changeStyle(element2.style);
      traits.hasSolid ||= SOLID.test(element2.style.display);
      traits.hasBreaks ||= isBreak(element2.style.breakBefore) || isBreak(element2.style.breakAfter);
      const height = element2.matches(KEEPS_HEIGHT) ? null : freedHeight(element2.style);
      if (height) element2.style.cssText += `; ${height}`;
    }
    return traits;
  }

  // src/section-text.ts
  var PICTURE = "￼";
  var XHTML = "http://www.w3.org/1999/xhtml";
  var SVG = "http://www.w3.org/2000/svg";
  var MATHML = "http://www.w3.org/1998/Math/MathML";
  var SPACES = /[\t\n\f\r ]+/g;
  var ASTRAL = /[\u{10000}-\u{10FFFF}]/gu;
  var INLINE = /* @__PURE__ */ new Set([
    "a",
    "abbr",
    "b",
    "bdi",
    "bdo",
    "big",
    "cite",
    "code",
    "data",
    "del",
    "dfn",
    "em",
    "font",
    "i",
    "ins",
    "kbd",
    "label",
    "mark",
    "q",
    "rb",
    "ruby",
    "s",
    "samp",
    "small",
    "span",
    "strike",
    "strong",
    "sub",
    "sup",
    "time",
    "tt",
    "u",
    "var",
    "wbr"
  ]);
  function isText(node) {
    return node.nodeType === Node.TEXT_NODE || node.nodeType === Node.CDATA_SECTION_NODE;
  }
  function isElement(node) {
    return node.nodeType === Node.ELEMENT_NODE;
  }
  function isPicture({ namespaceURI, localName }) {
    return namespaceURI === XHTML ? localName === "img" : namespaceURI === SVG ? localName === "svg" : namespaceURI === MATHML && localName === "math";
  }
  function isReading({ namespaceURI, localName }) {
    return namespaceURI === XHTML && (localName === "rt" || localName === "rp");
  }
  function nameOf(picture) {
    const name = picture.getAttribute("alt") ?? picture.getAttribute("aria-label") ?? picture.getAttribute("alttext") ?? (picture.localName === "math" ? picture.textContent : picture.querySelector("title")?.textContent);
    return (name ?? "").replace(SPACES, " ").trim();
  }
  function isSpace(code) {
    return code === 32 || code === 10 || code === 9 || code === 13 || code === 12;
  }
  function walk(data, afterSpace, see) {
    let inSpace = afterSpace;
    for (let unit = 0; unit < data.length; unit++) {
      const code = data.charCodeAt(unit);
      const space = isSpace(code);
      if ((!space || !inSpace) && see(unit)) return;
      inSpace = space;
      if (code >= 55296 && code < 56320 && data.charCodeAt(unit + 1) >> 10 === 55) unit++;
    }
  }
  function firstIndex(low, high, isThere) {
    while (low < high) {
      const middle = low + high >> 1;
      if (isThere(middle)) high = middle;
      else low = middle + 1;
    }
    return low;
  }
  var SectionText = class {
    leaves;
    /** Where a paragraph or another line begins that the book itself begins. */
    breaks;
    length;
    text;
    /** The characters that take two code units. */
    astral;
    constructor(body) {
      const leaves = [];
      const breaks = [];
      let text = "";
      let length = 0;
      let afterSpace = true;
      let begins = true;
      const settle = (character) => {
        if (begins && breaks.at(-1) !== character) breaks.push(character);
        begins = false;
      };
      const addText = (node2) => {
        const spaced = node2.data.replace(SPACES, " ");
        const counted = afterSpace && spaced.startsWith(" ") ? spaced.slice(1) : spaced;
        if (counted === "") return;
        const size = counted.length - (counted.match(ASTRAL)?.length ?? 0);
        if (counted !== " ") settle(length + (counted.startsWith(" ") ? 1 : 0));
        leaves.push({ node: node2, start: length, end: length + size, afterSpace });
        text += counted;
        length += size;
        afterSpace = counted.endsWith(" ");
      };
      const addPicture = (node2) => {
        settle(length);
        leaves.push({ node: node2, start: length, end: length + 1, afterSpace: false });
        text += PICTURE;
        length++;
        afterSpace = false;
      };
      let node = body.firstChild;
      while (node) {
        let goesInside = false;
        if (isText(node)) {
          addText(node);
        } else if (isElement(node)) {
          if (isPicture(node)) addPicture(node);
          else if (!isReading(node)) {
            if (!INLINE.has(node.localName)) begins = true;
            goesInside = node.firstChild !== null;
          }
        }
        if (goesInside) {
          node = node.firstChild;
          continue;
        }
        while (node && !node.nextSibling) {
          node = node.parentNode === body ? null : node.parentNode;
          if (node && !INLINE.has(node.localName)) begins = true;
        }
        node = node?.nextSibling ?? null;
      }
      this.leaves = leaves;
      this.breaks = breaks;
      this.text = text;
      this.length = length;
      this.astral = length === text.length ? [] : [...text].flatMap((character, index) => character.length > 1 ? [index] : []);
    }
    slice(start, end) {
      return this.text.slice(this.unitAt(start), this.unitAt(end));
    }
    /** The code unit in `slice(0, …)` at which a character begins. */
    unitAt(character) {
      const inside = Math.max(0, Math.min(character, this.length));
      return inside + firstIndex(0, this.astral.length, (index) => this.astral[index] >= inside);
    }
    /** The leaf that holds a character. */
    leafOf(character) {
      const index = firstIndex(0, this.leaves.length, (leaf) => this.leaves[leaf].end > character);
      return this.leaves[index] ?? null;
    }
    /** The leaves that hold a part of a passage. */
    leavesOf(start, end) {
      const first = firstIndex(0, this.leaves.length, (leaf) => this.leaves[leaf].end > start);
      const last = firstIndex(first, this.leaves.length, (leaf) => this.leaves[leaf].start >= end);
      return this.leaves.slice(first, last);
    }
    /** The part of a leaf's node that holds the characters from `start` to `end`. */
    rangeIn(leaf, start, end) {
      const { node } = leaf;
      const range = node.ownerDocument.createRange();
      if (!isText(node)) {
        range.selectNode(node);
        return range;
      }
      range.setStart(node, start <= leaf.start ? this.firstUnit(leaf) : this.unitIn(leaf, start));
      range.setEnd(node, end >= leaf.end ? node.data.length : this.unitIn(leaf, end));
      return range;
    }
    firstUnit(leaf) {
      return this.unitIn(leaf, leaf.start);
    }
    unitIn(leaf, character) {
      const { data } = leaf.node;
      let found = data.length;
      let count = leaf.start;
      walk(data, leaf.afterSpace, (unit) => {
        if (count++ < character) return false;
        found = unit;
        return true;
      });
      return found;
    }
    /** The character at a point in the document, as `caretPositionFromPoint` gives it: the one that stands behind it. */
    characterAt(node, offset) {
      if (!isText(node)) {
        const child = node.childNodes[offset];
        return child ? this.leavesFrom(child)?.start ?? this.length : this.endOf(node);
      }
      const leaf = this.leaves[this.indexOfLeaf(node)];
      if (leaf?.node !== node) return leaf?.start ?? this.length;
      let count = leaf.start;
      walk(node.data, leaf.afterSpace, (unit) => {
        if (unit >= offset) return true;
        count++;
        return false;
      });
      return count;
    }
    /** The first leaf that is `node`, lies in it or follows it. */
    leavesFrom(node) {
      return this.leaves[this.indexOfLeaf(node)] ?? null;
    }
    indexOfLeaf(node) {
      return firstIndex(0, this.leaves.length, (index) => {
        const other = this.leaves[index].node;
        return other === node || (node.compareDocumentPosition(other) & Node.DOCUMENT_POSITION_FOLLOWING) !== 0;
      });
    }
    /** The end of what an element holds. */
    endOf(element2) {
      const index = firstIndex(0, this.leaves.length, (leaf) => {
        const { node } = this.leaves[leaf];
        const position = element2.compareDocumentPosition(node);
        return node !== element2 && (position & Node.DOCUMENT_POSITION_FOLLOWING) !== 0 && (position & Node.DOCUMENT_POSITION_CONTAINED_BY) === 0;
      });
      return index === 0 ? 0 : this.leaves[index - 1].end;
    }
    /** The first character of an element that is no white space, or the last one of the section. */
    placeOf(element2) {
      const from = this.leavesFrom(element2)?.start ?? this.length;
      return from >= this.length ? Math.max(0, this.length - 1) : this.pastSpace(from);
    }
    /** The first character from `from` on that is no white space. */
    pastSpace(from) {
      let character = from;
      while (character < this.length && this.slice(character, character + 1) === " ") character++;
      return character < this.length ? character : Math.max(0, this.length - 1);
    }
    /** The start and end of the paragraph that holds a character. */
    paragraphOf(character) {
      const next = firstIndex(0, this.breaks.length, (index) => this.breaks[index] > character);
      return { start: this.breaks[next - 1] ?? 0, end: this.breaks[next] ?? this.length };
    }
    /** The parts of a passage that stand in one node and one paragraph. A picture has the words that name it. */
    *pieces(start, end) {
      for (const leaf of this.leavesOf(start, end)) {
        for (let from = Math.max(leaf.start, start); from < Math.min(leaf.end, end); ) {
          const paragraph = this.paragraphOf(from);
          const to = Math.min(paragraph.end, leaf.end, end);
          const text = isText(leaf.node) ? this.slice(from, to) : nameOf(leaf.node);
          yield { node: leaf.node, paragraph: paragraph.start, text };
          from = to;
        }
      }
    }
    /** A passage as it is read aloud, with a new line for each paragraph and with the names of pictures. */
    spoken(start, end) {
      const paragraphs = /* @__PURE__ */ new Map();
      for (const { paragraph, text } of this.pieces(start, end)) {
        paragraphs.set(paragraph, (paragraphs.get(paragraph) ?? "") + text);
      }
      return [...paragraphs.values()].map((text) => text.trim()).filter((text) => text !== "").join("\n");
    }
    /** A passage as one copies it, with a new line for each paragraph and without pictures. */
    passage(start, end) {
      const parts = [];
      for (let from = start; from < end; ) {
        const to = Math.min(this.paragraphOf(from).end, end);
        parts.push(this.slice(from, to).replaceAll(PICTURE, "").trim());
        from = Math.max(to, from + 1);
      }
      return parts.filter((part) => part !== "").join("\n");
    }
  };

  // src/section-pictures.ts
  var XLINK = "http://www.w3.org/1999/xlink";
  var GIVE_UP_MS = 45e3;
  var CONFIRM_MS = 200;
  var WAITS = "data-baander-waiting";
  var FAILED = "data-baander-failed";
  var isImage = (element2) => "naturalWidth" in element2;
  var SectionPicture = class {
    element;
    /** What its publisher calls it. */
    name;
    address;
    state = "loading";
    /** Whether its own size is known, which comes before the rest of it. */
    isSized = false;
    /** How often it was asked for again. */
    tries = 0;
    /** What a drawing has answered, which has to be asked what became of its picture. */
    drawn = null;
    onAnswer;
    begun = performance.now();
    failedSince = null;
    constructor(element2, address, onAnswer) {
      this.element = element2;
      this.address = address;
      this.onAnswer = onAnswer;
      this.name = nameOf(isImage(element2) ? element2 : element2.ownerSVGElement ?? element2);
    }
    /** Finds out what became of it, and says whether that is news. A frame without scripts reports nothing in WebKit. */
    look() {
      const { state, isSized } = this.element.hasAttribute(WAITS) ? this.begin() : this.whatIsTold();
      const isNews = state !== this.state || isSized !== this.isSized;
      if (!isNews) return false;
      this.state = state;
      this.isSized = isSized;
      this.element.toggleAttribute(FAILED, state === "failed");
      return true;
    }
    /** Waits for the file from now on. */
    begin() {
      Object.assign(this, { begun: performance.now(), failedSince: null, drawn: null });
      return { state: "loading", isSized: false };
    }
    whatIsTold() {
      const { isOver, isSized } = this.ask();
      if (isOver && isSized) return { state: "shown", isSized };
      const now = performance.now();
      this.failedSince = isOver ? this.failedSince ?? now : null;
      const hasFailed = this.failedSince !== null && now - this.failedSince >= CONFIRM_MS;
      return { state: hasFailed || now - this.begun > GIVE_UP_MS ? "failed" : "loading", isSized };
    }
    ask() {
      const { element: element2 } = this;
      if (isImage(element2)) return { isOver: element2.complete, isSized: element2.naturalWidth > 0 };
      if (this.drawn) return this.drawn;
      const answer = this.drawn = { isOver: false, isSized: false };
      element2.decode().then(() => true, () => false).then((isSized) => {
        Object.assign(answer, { isOver: true, isSized });
        if (this.drawn === answer) this.onAnswer();
      });
      return answer;
    }
    tryAgain() {
      Object.assign(this, this.begin(), { tries: this.tries + 1 });
      this.load();
      this.element.removeAttribute(FAILED);
    }
    /** WebKit takes the address that it has once more only after that was gone. */
    load() {
      for (const [namespace, name] of [[null, "src"], [null, "href"], [XLINK, "xlink:href"]]) {
        const address = this.element.getAttributeNS(namespace, name.replace("xlink:", ""));
        if (address === null) continue;
        this.element.removeAttributeNS(namespace, name.replace("xlink:", ""));
        this.element.setAttributeNS(namespace, name, address);
      }
    }
  };
  var SectionPictures = class {
    pictures;
    /** @param onAnswer hears at once what a drawing says of its picture, and of one that the app has put in line */
    constructor(document2, onAnswer) {
      const files = new URL(".", document2.URL).href;
      const drawn = [...document2.querySelectorAll("svg image")].filter((image) => !image.closest("defs, mask, pattern, clipPath"));
      this.pictures = [...document2.images, ...drawn].flatMap((element2) => {
        const address = isImage(element2) ? element2.src : new URL(element2.href.baseVal, document2.URL).href;
        return address.startsWith(files) && address !== document2.URL ? [new SectionPicture(element2, address, onAnswer)] : [];
      });
      new MutationObserver((changes) => {
        for (const { target } of changes) this.pictures.find(({ element: element2 }) => element2 === target)?.begin();
        onAnswer();
      }).observe(document2, { subtree: true, attributeFilter: [WAITS] });
    }
    /** Finds out what became of them, and says whether that is news. */
    look() {
      return this.pictures.map((picture) => picture.look()).includes(true);
    }
    get areComing() {
      return this.pictures.some(({ state }) => state === "loading");
    }
    get shown() {
      return this.pictures.filter(({ state }) => state === "shown");
    }
    get missing() {
      return this.pictures.filter(({ state }) => state !== "shown");
    }
  };

  // src/look.ts
  var TWO_PAGES_FROM = 880;
  var LONGEST_LINE = 38;
  var MARGINS = {
    narrow: { aside: [0.04, 12, 28], above: [0.03, 16, 32] },
    normal: { aside: [0.08, 22, 64], above: [0.08, 28, 64] },
    wide: { aside: [0.15, 36, 130], above: [0.09, 40, 96] }
  };
  var BUTTON_ROOM = { from: 440, least: 46 };
  var NARROW_COLUMN = 30;
  var NARROWEST_COLUMN = 14;
  var HYPHENS = `
  body { hyphens: auto; -webkit-hyphens: auto }
  h1, h2, h3, h4, h5, h6, pre, code, kbd, samp { hyphens: manual; -webkit-hyphens: manual }
`;
  var WHOLE_WORDS = "body, body * { hyphens: manual !important; -webkit-hyphens: manual !important }";
  var LINES_FROM_START = `:root { ${JUSTIFIED}: start }`;
  var WITHOUT_SIGNS = `[${FAILED}] { opacity: 0 !important }`;
  var LINES = { printed: null, wide: 1.75, wider: 2.1 };
  var LINES_OF_A_SIGN = 3;
  var INVERTED = "invert(1) hue-rotate(180deg)";
  function share([part, least, most], of) {
    return Math.round(clamp(of * part, least, most));
  }
  function pagesShown(look, stage) {
    if (look.flow === "scroll" || look.pages === "one") return 1;
    return look.pages === "two" || stage.width >= TWO_PAGES_FROM ? 2 : 1;
  }
  function pageRoom(look, stage, kind) {
    if (kind === "plate") {
      const { shown: shown2, page, margin: margin2 } = pageRoom(look, stage, "text");
      return { shown: 1, page: { ...page, width: page.width * shown2 }, margin: { ...margin2, below: margin2.y } };
    }
    const isVertical = kind === "vertical";
    const shown = isVertical ? 1 : pagesShown(look, stage);
    const slot = Math.floor(stage.width / shown);
    const margins = MARGINS[look.margins];
    const aside = share(margins.aside, slot);
    const hasButtonRoom = look.margins !== "narrow" && slot >= BUTTON_ROOM.from;
    const y = share(margins.above, stage.height);
    const margin = {
      x: hasButtonRoom ? Math.max(aside, BUTTON_ROOM.least) : aside,
      y,
      below: look.flow === "pages" ? Math.max(y, look.roomBelow ?? 0) : y
    };
    const widest = isVertical ? stage.height * 1.5 : LONGEST_LINE * look.size;
    const width = Math.max(1, Math.min(slot, Math.round(widest) + 2 * margin.x));
    return { shown, page: { width, height: Math.floor(stage.height) }, margin };
  }
  var paperTint = (look) => look.paper === "warm" || look.paper === "dimmed" ? reader_default.paper[look.paper].multiply : null;
  var inks = (look) => reader_default.marks[look.paper === "inverted" ? "inverted" : "light"];
  function apart(color) {
    return { color: color.slice(0, 7), opacity: parseInt(color.slice(7), 16) / 255 };
  }
  function inksOf(look) {
    const colors = inks(look);
    return {
      fill: (color) => apart(colors[color].fill),
      line: (color) => colors[color].line,
      selection: apart(colors.selection),
      find: colors.find,
      cursor: colors.cursor,
      edge: colors.edge,
      blend: look.paper === "inverted" ? "normal" : "multiply"
    };
  }
  var SIMPLE = (font) => `
  :root { color: #000 !important; background: #fff !important }
  body, body :not(svg, svg *, math, math *) {
    font-family: ${font} !important;
    color: #000 !important;
    background: none !important;
    border-color: currentColor !important;
    text-shadow: none !important;
    box-shadow: none !important;
  }
  body :is(pre, code, kbd, samp, tt), body :is(pre, code) * { font-family: monospace !important }
  a[href] { text-decoration: underline !important }
`;
  var NEVER_SPACED = ["ar", "fa", "ur", "ps", "sd", "ug", "ckb", "hi", "mr", "ne", "sa", "bn", "pa", "zh", "ja", "ko", "th", "lo", "km", "my"].map((language) => `:lang(${language})`).join(", ");
  var SPACING = ({ letters, words }) => `
  body, body :not(svg, svg *, math, math *) { letter-spacing: ${letters}em !important; word-spacing: ${words}em !important }
  body :is(pre, code, kbd, samp, tt), body :is(pre, code) *, body:is(${NEVER_SPACED}), body :is(${NEVER_SPACED}) {
    letter-spacing: normal !important;
    word-spacing: normal !important;
  }
  svg, math { letter-spacing: normal; word-spacing: normal }
`;
  var SPACED = (height) => `
  body :is(p, li, dd, dt, div, blockquote, td, th, figcaption, pre):not(:is(h1, h2, h3, h4, h5, h6) *) {
    line-height: ${height} !important;
  }
`;
  function sectionStyle(look, column) {
    const height = LINES[look.lines];
    const spacing = look.simple ? look.simpleSpacing : void 0;
    const isNarrow = column < (spacing ? NARROWEST_COLUMN : NARROW_COLUMN) * look.size;
    return `
    *, *::before, *::after { transition: none !important; animation: none !important }
    body { overflow-wrap: break-word }
    ${isNarrow ? HYPHENS : spacing ? WHOLE_WORDS : ""}
    img, svg:not(svg svg), video { max-width: 100% !important; max-height: calc(100 * var(--book-height)) !important; break-inside: avoid }
    img { object-fit: contain }
    ${WITHOUT_SIGNS}
    pre { white-space: pre-wrap }
    h1, h2, h3, h4, h5, h6 { break-inside: avoid; break-after: avoid }
    ${height ? SPACED(height) : ""}
    ${look.simple ? SIMPLE(look.simpleFont ?? "system-ui, sans-serif") : ""}
    ${spacing ? SPACING(spacing) + LINES_FROM_START : ""}
  `;
  }

  // src/links.ts
  var EPUB = "http://www.idpf.org/2007/ops";
  var XLINK2 = "http://www.w3.org/1999/xlink";
  var FRAGMENT = "#baander-link-";
  var OUTSIDE = /^(?:https?|mailto):/i;
  function marks(element2, attribute, values) {
    const named = attribute === "role" ? element2.getAttribute("role") : element2.getAttributeNS(EPUB, "type");
    return (named ?? "").split(/\s+/).some((value) => values.includes(value));
  }
  var isNoteLink = (link) => marks(link, "role", ["doc-noteref"]) || marks(link, "type", ["noteref"]);
  var isBackLink = (link) => marks(link, "role", ["doc-backlink"]) || marks(link, "type", ["backlink"]);
  function placeIn(address, section) {
    const parts = /^(?:(\d+)\.xhtml)?(?:#(.*))?$/s.exec(address);
    if (!parts) return null;
    const [, file, fragment] = parts;
    let element2 = fragment ?? null;
    try {
      element2 &&= decodeURIComponent(element2);
    } catch {
    }
    return { section: file ? Number(file) : section, element: element2 === "" ? null : element2 };
  }
  var SectionLinks = class {
    links = [];
    constructor(document2, section) {
      for (const element2 of document2.querySelectorAll("a, area")) {
        const address = element2.getAttribute("href") ?? element2.getAttributeNS(XLINK2, "href");
        const outside = element2.getAttribute("data-outside");
        const to = outside ? OUTSIDE.test(outside) ? { address: outside } : null : address === null ? null : placeIn(address, section);
        if (!to) continue;
        element2.removeAttributeNS(XLINK2, "href");
        element2.setAttribute("href", FRAGMENT + this.links.length);
        element2.setAttribute("tabindex", "-1");
        this.links.push({ element: element2, to, isNote: isNoteLink(element2) });
      }
    }
    /** The links in an element. */
    within(element2) {
      return this.links.filter((link) => element2.contains(link.element));
    }
    /** The link that holds an element, if one does. */
    holding(element2) {
      const holder = element2?.closest("a, area");
      return holder ? this.named(holder.getAttribute("href") ?? "") : null;
    }
    /** The link that holds a part of some words. */
    over(text, start, end) {
      for (const { node } of text.leavesOf(start, end)) {
        const link = this.holding(node.parentElement);
        if (link) return link;
      }
      return null;
    }
    /** The link that an address leads to. */
    named(address) {
      const at2 = address.indexOf(FRAGMENT);
      return at2 === -1 ? null : this.links[Number(address.slice(at2 + FRAGMENT.length))] ?? null;
    }
  };

  // src/notes.ts
  var LONGEST_NOTE = 2e4;
  var NUMBER = /^\d{1,4}$/;
  var SIGN = /^[*†‡§¶‖]{1,4}$/;
  var IN_BRACKETS = new RegExp("^[[({]\\s*(?:\\d{1,4}|\\p{L}|[*†‡§¶‖]{1,4})\\s*[\\])}]$", "u");
  var SHORT_NOTE = 3e3;
  var AT_START = 12;
  var NEAR = 200;
  function isRaised(link) {
    if (link.closest("sup") || link.querySelector("sup")) return true;
    const view2 = link.ownerDocument.defaultView;
    const inline = [link, link.firstElementChild, link.parentElement].filter((element2) => element2 !== null);
    return inline.some((element2) => {
      const { verticalAlign = "", display = "" } = view2?.getComputedStyle(element2) ?? {};
      return display.startsWith("inline") && (verticalAlign === "super" || verticalAlign === "text-top" || parseFloat(verticalAlign) > 0);
    });
  }
  function labelOf({ element: element2 }) {
    const label = element2.textContent?.trim() ?? "";
    const before = element2.previousSibling?.textContent?.trimEnd().at(-1) ?? "";
    const behind = element2.nextSibling?.textContent?.trimStart().at(0) ?? "";
    return "[({".includes(before || " ") && "])}".includes(behind || " ") ? before + label + behind : label;
  }
  function looksLikeNote(link, { text }) {
    if (!("section" in link.to) || link.to.element === null || isBackLink(link.element) || link.element.closest("nav")) return false;
    const label = labelOf(link);
    if (!SIGN.test(label) && !IN_BRACKETS.test(label) && !(NUMBER.test(label) && isRaised(link.element))) return false;
    const place = text.placeOf(link.element);
    return new RegExp("\\p{L}", "u").test(text.slice(text.paragraphOf(place).start, place));
  }
  function wayBack(link, from, target, { text, links }) {
    const holder = holderOf(target);
    const heading = "h1, h2, h3, h4, h5, h6";
    const start = text.placeOf(holder);
    const isShort = text.endOf(holder) - start <= SHORT_NOTE && text.placeOf(target) - start <= AT_START;
    if (!isShort || holder.localName === "body" || holder.closest(heading) || holder.querySelector(heading)) return null;
    const number = from.text.placeOf(link.element);
    const paragraph = from.text.paragraphOf(number);
    const leadsBack = ({ to }) => {
      const named = "section" in to && to.section === from.number && to.element !== null ? from.elementNamed(to.element) : null;
      if (!named) return false;
      const place = from.text.placeOf(named);
      return place >= paragraph.start && place < paragraph.end || Math.abs(place - number) <= NEAR;
    };
    return links.within(holder).find((other) => other.element !== link.element && leadsBack(other))?.element ?? null;
  }
  var noteNumber = (label) => label.replaceAll(/^[[({]\s*|\s*[\])}]$/g, "");
  function holderOf(target) {
    const inline = "a, span, sup, sub, b, i, em, strong, small";
    let holder = target;
    while (holder.matches(inline) && holder.parentElement && holder.parentElement.localName !== "body") {
      holder = holder.parentElement;
    }
    return holder.localName === "dt" && holder.nextElementSibling ? holder.nextElementSibling : holder;
  }
  function noteAt(target, text, back = null) {
    const holder = holderOf(target);
    const start = text.placeOf(holder);
    const end = Math.min(text.endOf(holder), start + LONGEST_NOTE);
    const paragraphs = [];
    let paragraph = -1;
    for (const { node, paragraph: own, text: said } of text.pieces(start, end)) {
      const parent = node.parentElement;
      const link = parent?.closest("a") ?? null;
      if (!parent || said === "" || link && (link === back || isBackLink(link))) continue;
      if (own !== paragraph) paragraphs.push([]);
      paragraph = own;
      paragraphs.at(-1)?.push({
        text: said,
        bold: parent.closest("b, strong") !== null,
        italic: parent.closest("i, em, cite") !== null,
        raised: parent.closest("sup") !== null
      });
    }
    return paragraphs.map(trimmed).filter((runs) => runs.length > 0);
  }
  function trimmed(runs) {
    return runs.map((run, index) => ({
      ...run,
      text: (index === 0 ? run.text.trimStart() : run.text).replace(index === runs.length - 1 ? /\s+$/ : /$^/, "")
    })).filter(({ text }) => text !== "");
  }

  // src/flow.ts
  function goalOf(goal, sheet) {
    const { content } = sheet;
    if (!content || "end" in goal) return Math.max(0, (content?.text.length ?? 1) - 1);
    if ("character" in goal) return Math.max(0, Math.min(goal.character || 0, content.text.length - 1));
    const element2 = content.elementNamed(goal.element);
    return element2 ? content.text.placeOf(element2) : 0;
  }
  function animate(ms, paint, onEnd) {
    const begun = performance.now();
    let frame = 0;
    const step = (now) => {
      const share2 = Math.max(0, Math.min((now - begun) / ms, 1));
      paint(1 - (1 - share2) ** 3);
      if (share2 < 1) frame = requestAnimationFrame(step);
      else onEnd();
    };
    frame = requestAnimationFrame(step);
    return () => {
      cancelAnimationFrame(frame);
      paint(1);
      onEnd();
    };
  }
  var TURN_MS = 120;

  // src/pages-flow.ts
  var BEYOND = 0.25;
  var PagesFlow = class {
    host;
    /** Cuts the pages off at the edges of their sheet, also while they move. */
    window = document.createElement("div");
    spreads = [];
    stop = null;
    /** Where to go once its section is there. */
    pending = null;
    /** A turn that was asked for while the section was on its way. */
    waiting = null;
    /** The pages before and after those in sight, as long as neither these nor a layout change. */
    beside = /* @__PURE__ */ new Map();
    finishMove = null;
    dragged = 0;
    preparing;
    sight = null;
    anchor = null;
    constructor(host) {
      this.host = host;
      Object.assign(this.window.style, { position: "absolute", top: "0", bottom: "0", overflow: "hidden" });
      host.stage.append(this.window);
      this.spreads = host.book.spreads(pagesShown(host.look, host.size));
    }
    get sheets() {
      const sheets = this.stop ? this.sheetsOf(this.stop.spread) : [];
      return this.host.book.rightToLeft ? sheets.toReversed() : sheets;
    }
    sheetsOf(spread) {
      return spread.map((section) => this.host.sheet(section));
    }
    // Layout
    /** The room of a section's pages. The pages of vertical text are known when it is there. */
    roomOf(sheet) {
      return pageRoom(this.host.look, this.host.size, sheet.kind);
    }
    /** Puts the sheets of a spread into the window and lays them out, unless that is done already. */
    prepare(spread) {
      const { look, size } = this.host;
      const sheets = this.sheetsOf(spread);
      const fixed = spread.flatMap(({ fixedSize }) => fixedSize ? [fixedSize] : []);
      const height = this.fixedHeight(fixed);
      sheets.forEach((sheet, index) => {
        this.load(sheet);
        const layout = JSON.stringify([look, size, height, sheet.state === "ready"]);
        if (sheet.laidFor === layout) return;
        sheet.laidFor = layout;
        const own = fixed[index];
        if (own) sheet.layFixed(own, height / own.height, look);
        else sheet.layPages(this.roomOf(sheet), look);
        if (sheet.state === "ready") this.host.onLaid(sheet);
      });
      return sheets;
    }
    /** A frame loads as soon as it stands in the page, and again when it is moved to another place in it. */
    load(sheet) {
      if (sheet.element.isConnected) return;
      sheet.element.style.visibility = "hidden";
      this.window.append(sheet.element);
    }
    /** The height of a fixed page beside its partner, so that both are whole and equally high. */
    fixedHeight(pages) {
      const { width, height } = this.host.size;
      const breadth = pages.reduce((sum, page) => sum + page.width / page.height, 0);
      return breadth === 0 ? height : Math.min(height, width / breadth);
    }
    /** How many pages of a spread are shown at once, and how many it has. */
    countOf(spread) {
      const [sheet] = this.sheetsOf(spread);
      if (spread[0].fixedSize || sheet.state !== "ready") return { shown: 1, pages: 1 };
      return { shown: this.roomOf(sheet).shown, pages: sheet.content?.pages ?? 1 };
    }
    // Movement
    go(goal, by) {
      const spread = this.spreadOf(goal.section);
      if (!spread) return;
      this.finishMove?.();
      this.pending = { goal, by };
      this.waiting = null;
      this.stop = { spread, page: 0 };
      this.beside.clear();
      this.arrive();
    }
    /** A section that only a link leads to has a spread of its own. */
    spreadOf(number) {
      const section = this.host.book.section(number);
      return this.spreads.find((spread) => spread.some((other) => other.number === number)) ?? (section && [section]);
    }
    /** Shows the spread of the goal, blank as long as it is on its way, and its page when it is there. */
    arrive() {
      if (!this.stop) return;
      const { spread } = this.stop;
      const sheets = this.prepare(spread);
      const isThere = this.host.hasRoom && sheets.every(({ state }) => state === "ready");
      if (isThere && this.pending) {
        const { goal, by } = this.pending;
        const sheet = sheets.find(({ section }) => section.number === goal.section) ?? sheets[0];
        const character = goalOf(goal, sheet);
        this.pending = null;
        this.stop = { spread, page: this.pageOf(sheet, character) };
        this.beside.clear();
        this.anchor = { section: sheet.section.number, character };
        this.paint(this.stop);
        this.look(by, by === "turn");
      } else {
        this.paint(this.stop);
      }
      sheets.forEach((sheet) => this.host.onState(sheet));
      this.prepareNeighbours();
      if (this.isLoading) return;
      const { waiting: waiting2 } = this;
      this.waiting = null;
      if (waiting2 && isThere) this.turn(waiting2);
    }
    /** Nobody has seen the pages in sight yet, so a turn would pass over them. */
    get isLoading() {
      return this.sheets.some(({ state }) => state === "loading");
    }
    /** The first of the pages that are shown with a character. */
    pageOf(sheet, character) {
      const { shown } = this.countOf([sheet.section]);
      const page = sheet.content?.layout?.kind === "pages" ? sheet.content.pageAt(character) : 0;
      return page - page % shown;
    }
    /** Finds out what is in sight and says so. A turn is what the next layout holds on to. */
    look(by, holds) {
      this.sight = this.see();
      if (this.sight && holds) this.anchor = this.sight.start;
      this.host.onSight(by);
    }
    /** The pages that a turn leads to. A finger asks for them at each movement. */
    neighbour(step) {
      const known = this.beside.get(step);
      if (known !== void 0) return known;
      const found = this.findNeighbour(step);
      this.beside.set(step, found);
      return found;
    }
    findNeighbour(step) {
      const from = this.stop;
      if (!from) return null;
      const page = this.seek(from.spread, from.page + step * this.countOf(from.spread).shown, step);
      if (page !== null) return { spread: from.spread, page };
      const [section] = from.spread;
      const index = this.spreads.indexOf(from.spread);
      const spread = index !== -1 ? this.spreads[index + step] : step === 1 ? this.spreads.find(([other]) => other.number > section.number) : this.spreads.findLast(([other]) => other.number < section.number);
      if (!spread) return null;
      this.prepare(spread);
      const { shown, pages } = this.countOf(spread);
      const first = step === 1 ? 0 : Math.floor((pages - 1) / shown) * shown;
      return { spread, page: this.seek(spread, first, step) ?? first };
    }
    /** The first pages from `page` on that show something: books leave blank ones where a chapter begins on a new page. */
    seek(spread, page, step) {
      const { shown, pages } = this.countOf(spread);
      const [{ content }] = this.sheetsOf(spread);
      for (let next = page; next >= 0 && next < pages; next += step * shown) {
        if (content?.layout?.kind !== "pages" || !content.isBlank(next, shown)) return next;
      }
      return null;
    }
    turn(step) {
      if (this.isLoading) {
        this.waiting = step;
        return;
      }
      this.finishMove?.();
      const next = this.neighbour(step);
      if (!next) return this.host.onEdge(step === 1 ? "end" : "start");
      this.moveTo(next, step);
    }
    nudge(step) {
      this.turn(step);
      return true;
    }
    /** Turns to the pages before or after, from where a finger has moved them to. */
    moveTo(next, step) {
      const from = this.stop;
      if (!from) return;
      const { rightToLeft } = this.host.book;
      const side = step === 1 === !rightToLeft ? 1 : -1;
      const begun = Math.min(1, Math.abs(this.dragged) / this.stride(from, next));
      this.dragged = 0;
      this.stop = next;
      this.beside.clear();
      this.pending = null;
      const sheets = this.prepare(next.spread);
      if (sheets.some(({ state }) => state !== "ready")) {
        const number = (step === 1 ? next.spread[0] : next.spread[next.spread.length - 1]).number;
        this.pending = { goal: step === 1 ? { section: number, character: 0 } : { section: number, end: true }, by: "turn" };
        sheets.forEach((sheet) => this.host.onState(sheet));
      }
      const isStill = this.host.isStill || [...this.sheetsOf(from.spread), ...sheets].some((sheet) => sheet.content?.isVertical);
      const end = () => {
        this.finishMove = null;
        this.paint(this.stop ?? next);
        this.prepareNeighbours();
      };
      if (isStill) {
        end();
      } else {
        this.paint(from, next, side, begun);
        this.finishMove = animate(TURN_MS, (share2) => this.paint(from, next, side, begun + (1 - begun) * share2), end);
      }
      if (!this.pending) {
        this.look("turn", true);
        sheets.forEach((sheet) => this.host.onState(sheet));
      }
    }
    drag(by) {
      const { stop } = this;
      if (!stop || this.isLoading) return;
      this.finishMove?.();
      this.dragged = by;
      const side = by < 0 ? 1 : -1;
      const next = this.neighbour(side === 1 === !this.host.book.rightToLeft ? 1 : -1);
      if (this.sheetsOf(stop.spread).some((sheet) => sheet.content?.isVertical)) return;
      if (!next) return this.paint(stop, null, side, Math.abs(by) * BEYOND / this.stride(stop, stop));
      this.prepare(next.spread);
      this.paint(stop, next, side, Math.min(1, Math.abs(by) / this.stride(stop, next)));
    }
    release(turns) {
      const { stop, dragged } = this;
      if (!stop || dragged === 0) return;
      const side = dragged < 0 ? 1 : -1;
      const step = side === 1 === !this.host.book.rightToLeft ? 1 : -1;
      const next = this.neighbour(step);
      if (turns && next) return this.moveTo(next, step);
      const begun = Math.min(1, Math.abs(dragged) * (next ? 1 : BEYOND) / this.stride(stop, next ?? stop));
      this.dragged = 0;
      const end = () => {
        this.finishMove = null;
        this.paint(stop);
        if (turns) this.host.onEdge(step === 1 ? "end" : "start");
      };
      if (this.host.isStill) end();
      else this.finishMove = animate(TURN_MS, (share2) => this.paint(stop, next, side, begun * (1 - share2)), end);
    }
    // Drawing
    widthOf(spread) {
      return this.sheetsOf(spread).reduce((sum, sheet) => sum + sheet.size.width, 0);
    }
    /** How far the pages move at a turn: by their sheet, or by the window where the next sheet has another size. */
    stride(from, to) {
      const [one, other] = [this.widthOf(from.spread), this.widthOf(to.spread)];
      return one === other && !from.spread[0].fixedSize ? one : this.host.size.width;
    }
    /**
     * Draws the pages, moved by a share of the way to others that lie at one side. Pages of one section move inside of their
     * frame, and sections with their frames.
     */
    paint(from, to = null, side = 1, share2 = 0) {
      const stride = to || share2 > 0 ? this.stride(from, to ?? from) : Math.max(this.widthOf(from.spread), 1);
      const isInside = to === null || to.spread === from.spread;
      this.window.style.width = `${stride}px`;
      this.window.style.left = `${Math.floor((this.host.size.width - stride) / 2)}px`;
      const seen = /* @__PURE__ */ new Set();
      const draw = (stop, slide, inside) => {
        let left = Math.floor((stride - this.widthOf(stop.spread)) / 2);
        for (const sheet of this.sheetsOf(stop.spread)) {
          seen.add(sheet);
          const top = Math.floor((this.host.size.height - sheet.size.height) / 2);
          Object.assign(sheet.element.style, {
            left: `${left}px`,
            top: `${top}px`,
            visibility: "visible",
            transform: slide === 0 ? "" : `translateX(${slide}px)`
          });
          this.scroll(sheet, stop.page, inside);
          left += sheet.size.width;
        }
      };
      draw(from, isInside ? 0 : -side * share2 * stride, isInside ? side * share2 * stride : 0);
      if (to && !isInside) draw(to, side * (1 - share2) * stride, 0);
      for (const element2 of this.window.children) {
        const isSeen = [...seen].some((sheet) => sheet.element === element2);
        if (!isSeen) element2.style.visibility = "hidden";
      }
    }
    scroll(sheet, page, by) {
      const { content, size } = sheet;
      if (content?.layout?.kind !== "pages") return;
      const { room } = content.layout;
      if (content.isVertical) return sheet.scrollTo({ x: 0, y: page * room.page.height });
      const x = page / room.shown * size.width;
      sheet.scrollTo({ x: (content.turnsLeft ? -x : x) + by, y: 0 });
    }
    // What is in sight
    see() {
      const sheets = this.sheets.filter(({ state }) => state === "ready");
      const pages = sheets.flatMap((sheet) => this.pagesOn(sheet));
      const [first] = pages;
      const last = pages.at(-1);
      return first && last ? { start: first.start, end: last.end, pages } : null;
    }
    pagesOn(sheet) {
      const { content, section: { number: section } } = sheet;
      if (!content || !this.stop) return [];
      const { page } = this.stop;
      const frame = this.boxOn(sheet);
      if (content.layout?.kind !== "pages") {
        return [{
          start: { section, character: 0 },
          end: { section, character: content.text.length },
          text: content.text.spoken(0, content.text.length),
          box: frame
        }];
      }
      const { room } = content.layout;
      const ends = Array.from({ length: room.shown + 1 }, (_, index) => content.firstOnPage(page + index) ?? content.text.length);
      return ends.slice(0, -1).flatMap((character, index) => page + index >= content.pages ? [] : [{
        start: { section, character },
        end: { section, character: ends[index + 1] },
        text: content.text.spoken(character, ends[index + 1]),
        box: {
          left: frame.left + (content.turnsLeft ? room.shown - 1 - index : index) * room.page.width,
          top: frame.top,
          width: room.page.width,
          height: room.page.height
        }
      }]);
    }
    /** Where a sheet rests on the stage once the pages stand still. */
    boxOn(sheet) {
      const spread = this.stop?.spread ?? [];
      const left = (this.host.size.width - this.widthOf(spread)) / 2;
      const before = this.sheetsOf(spread).slice(0, spread.indexOf(sheet.section)).reduce((sum, other) => sum + other.size.width, 0);
      return {
        left: Math.floor(left) + before,
        top: Math.floor((this.host.size.height - sheet.size.height) / 2),
        ...sheet.size
      };
    }
    areasOf(sheet) {
      const { layout, turnsLeft, pages } = sheet.content ?? { layout: null, turnsLeft: false, pages: 1 };
      if (layout?.kind !== "pages") return [{ left: 0, top: 0, ...sheet.size }];
      const { room: { shown, page, margin } } = layout;
      const count = Math.min(shown, pages - (this.stop?.page ?? 0));
      return Array.from({ length: count }, (_, index) => ({
        left: (turnsLeft ? shown - 1 - index : index) * page.width + margin.x,
        top: margin.y,
        width: page.width - 2 * margin.x,
        height: page.height - margin.y - margin.below
      }));
    }
    // Changes
    relay() {
      this.finishMove?.();
      const { look, size, book } = this.host;
      this.spreads = book.spreads(pagesShown(look, size));
      if (!this.stop) return;
      const [section] = this.stop.spread;
      const { waiting: waiting2 } = this;
      const kept = this.pending ?? { goal: this.anchor ?? { section: section.number, character: 0 }, by: "layout" };
      this.go(kept.goal, kept.by);
      if (this.isLoading) this.waiting = waiting2;
    }
    onSheet(sheet) {
      this.beside.clear();
      if (!this.stop) return;
      if (this.stop.spread.includes(sheet.section)) {
        if (this.pending) this.arrive();
        else this.relay();
      } else {
        this.prepareNeighbours();
      }
    }
    /** Loads and lays out what a turn needs next, after the pages have been drawn. */
    prepareNeighbours() {
      clearTimeout(this.preparing);
      this.preparing = setTimeout(() => {
        if (!this.stop || this.finishMove) return;
        const near = this.nearSpreads(this.stop.spread);
        this.host.keep(new Set([this.stop.spread, ...near].flat().map(({ number }) => number)));
        near.forEach((spread) => this.prepare(spread));
      });
    }
    nearSpreads(spread) {
      const [first] = spread;
      const last = spread[spread.length - 1];
      const numbers = [first.number, last.number];
      const next = this.spreads.find(([other]) => other.number > Math.max(...numbers));
      const before = this.spreads.findLast((other) => other[other.length - 1].number < Math.min(...numbers));
      return [next, before].filter((other) => other !== void 0);
    }
    show(sheet, character) {
      const { stop } = this;
      if (!stop) return;
      if (!stop.spread.includes(sheet.section)) return this.go({ section: sheet.section.number, character }, "turn");
      const page = this.pageOf(sheet, character);
      if (page === stop.page) return;
      this.finishMove?.();
      this.stop = { spread: stop.spread, page };
      this.beside.clear();
      this.paint(this.stop);
      this.look("turn", true);
    }
    mend() {
      if (!this.stop || this.finishMove || this.dragged !== 0) return;
      for (const sheet of this.sheets) {
        const to = sheet.wasScrolled();
        if (!to || sheet.content?.layout?.kind !== "pages") continue;
        const { room } = sheet.content.layout;
        const page = sheet.content.isVertical ? Math.round(to.y / room.page.height) : Math.round(Math.abs(to.x) / sheet.size.width) * room.shown;
        const isOther = page !== this.stop.page;
        this.stop = { spread: this.stop.spread, page: Math.max(0, Math.min(page, sheet.content.pages - 1)) };
        this.beside.clear();
        this.paint(this.stop);
        if (isOther) this.look("turn", true);
      }
    }
    dispose() {
      clearTimeout(this.preparing);
      this.finishMove?.();
      this.stop = null;
      this.window.remove();
    }
  };

  // src/scroll-flow.ts
  var TURN_STEP = 0.85;
  var ARROW_STEP = 0.25;
  var AHEAD = 1.5;
  var SAY_EVERY_MS = 200;
  var CHARACTER = 0.5;
  var LINE = 1.5;
  var EDGE = 1;
  var PICTURE2 = 160;
  var ScrollFlow = class {
    host;
    scroller = document.createElement("div");
    strip = document.createElement("div");
    sections;
    heights = /* @__PURE__ */ new Map();
    /** Where each section begins, and the end of the last one. */
    tops = [0];
    pending = null;
    /** The line that stays where it is when heights change, with its height on the strip. */
    held = null;
    /** The position that the engine itself has set, which is no scroll of the reader. */
    own = 0;
    /** The same before the browser rounds it, for a movement in many steps. */
    exact = 0;
    saying;
    finishMove = null;
    listening = new AbortController();
    sight = null;
    anchor = null;
    constructor(host) {
      this.host = host;
      this.sections = host.book.sections.filter(({ linear }) => linear);
      Object.assign(this.scroller.style, {
        position: "absolute",
        inset: "0",
        overflowX: "hidden",
        overflowY: "auto",
        overflowAnchor: "none",
        overscrollBehavior: "contain",
        scrollbarWidth: "none"
      });
      this.scroller.tabIndex = -1;
      this.scroller.dataset.scroller = "";
      this.strip.style.position = "relative";
      this.scroller.append(this.strip);
      this.scroller.addEventListener("scroll", () => this.onScroll(), { signal: this.listening.signal });
      host.stage.append(this.scroller);
    }
    // Layout
    roomOf(sheet) {
      return pageRoom(this.host.look, this.host.size, sheet?.kind ?? "text");
    }
    /** A page with a fixed layout is shown whole. */
    scaleOf({ fixedSize }) {
      const { width, height } = this.host.size;
      return fixedSize ? Math.min(width / fixedSize.width, height / fixedSize.height) : 1;
    }
    guess(section) {
      if (section.fixedSize) return section.fixedSize.height * this.scaleOf(section);
      const { page, margin } = this.roomOf(null);
      const { size } = this.host.look;
      const lines = section.length * CHARACTER * size / (page.width - 2 * margin.x);
      return Math.max(this.host.size.height / 2, lines * LINE * size + 2 * margin.y);
    }
    measure() {
      let top = 0;
      this.tops = [0, ...this.sections.map((section) => {
        top += Math.ceil(this.heights.get(section.number) ?? this.guess(section));
        return top;
      })];
      this.strip.style.height = `${top}px`;
    }
    indexOf(number) {
      return this.sections.findIndex((section) => section.number === number);
    }
    /** The index of the section at a height of the strip. */
    indexAt(top) {
      return Math.max(0, firstIndex(0, this.sections.length, (index) => this.tops[index + 1] > top));
    }
    near() {
      const { height } = this.host.size;
      const top = this.pending ? this.tops[this.indexOf(this.pending.goal.section)] : this.scroller.scrollTop;
      const last = this.sections.length - 1;
      return {
        first: Math.min(last, this.indexAt(top - AHEAD * height)),
        last: Math.min(last, this.indexAt(top + (1 + AHEAD) * height))
      };
    }
    /** Loads the sections near the sight, lays out those that are there, and lets go of all others. */
    fill() {
      const { look, size } = this.host;
      const { first, last } = this.near();
      const near = this.sections.slice(first, last + 1);
      this.host.keep(new Set(near.map(({ number }) => number)));
      let isLaid = false;
      for (const section of near) {
        const sheet = this.host.sheet(section);
        this.load(sheet);
        const layout = JSON.stringify([look, size, sheet.state === "ready"]);
        if (sheet.laidFor !== layout) {
          sheet.laidFor = layout;
          if (section.fixedSize) sheet.layFixed(section.fixedSize, this.scaleOf(section), look);
          else sheet.layStrip(this.roomOf(sheet), look);
          if (sheet.state === "ready") {
            isLaid = true;
            this.heights.set(section.number, sheet.size.height);
            this.host.onLaid(sheet);
          }
        }
      }
      if (isLaid) this.settle();
      for (const section of near) this.put(this.host.sheet(section));
    }
    load(sheet) {
      if (sheet.element.isConnected) return;
      sheet.element.style.visibility = "hidden";
      this.strip.append(sheet.element);
    }
    put(sheet) {
      const index = this.indexOf(sheet.section.number);
      if (index === -1) return;
      Object.assign(sheet.element.style, {
        left: `${Math.floor((this.host.size.width - sheet.size.width) / 2)}px`,
        top: `${this.tops[index]}px`,
        visibility: "visible",
        transform: ""
      });
    }
    /**
     * Puts the sections where their real heights lead to, without moving the words in sight: a font or a picture that comes
     * late changes the lines above them in their own section too.
     */
    settle() {
      const { pending, held } = this;
      const top = Math.abs(this.scroller.scrollTop - this.own) < 1 ? this.exact : this.scroller.scrollTop;
      const index = this.indexAt(top + EDGE);
      const inside = top - this.tops[index];
      this.measure();
      if (pending) return this.scrollTo(this.tops[this.indexOf(pending.goal.section)]);
      const now = held && this.topOf(held.place);
      if (held && now !== null) {
        this.held = { place: held.place, top: now };
        this.scrollTo(top + now - held.top);
      } else {
        this.scrollTo(this.tops[index] + inside);
      }
    }
    /** Where the line of a character begins on the strip, or the page of vertical text. */
    topOf({ section, character }) {
      const sheet = this.host.opened(section);
      const index = this.indexOf(section);
      const box = sheet?.state === "ready" && sheet.laidFor !== null ? sheet.content?.boxNear(character) : null;
      if (!sheet?.content || !box || index === -1) return null;
      const { content } = sheet;
      const inside = content.isVertical ? content.pageOf(box) * this.host.size.height : box.top * content.scale;
      return this.tops[index] + inside;
    }
    hold(place) {
      const top = this.topOf(place);
      this.held = top === null ? null : { place, top };
    }
    scrollTo(top) {
      this.exact = top;
      this.scroller.scrollTop = top;
      this.own = this.scroller.scrollTop;
    }
    // Movement
    go(goal, by) {
      this.finishMove?.();
      const section = this.host.book.section(goal.section);
      if (!section) return;
      const sections = section.linear ? this.host.book.sections.filter(({ linear }) => linear) : [section];
      if (sections.length !== this.sections.length || !this.sections.includes(section)) this.sections = sections;
      this.pending = { goal, by };
      this.measure();
      this.scrollTo(this.tops[this.indexOf(section.number)]);
      this.arrive();
    }
    arrive() {
      this.fill();
      if (!this.pending) return;
      const { goal, by } = this.pending;
      const section = this.host.book.section(goal.section);
      if (!section) return;
      const sheet = this.host.sheet(section);
      this.host.onState(sheet);
      if (!this.host.hasRoom || sheet.state !== "ready" || !sheet.content) return;
      this.pending = null;
      this.anchor = { section: section.number, character: goalOf(goal, sheet) };
      const top = this.tops[this.indexOf(section.number)];
      this.scrollTo("end" in goal ? top + sheet.size.height - this.host.size.height : this.topFor(this.anchor, sheet));
      this.hold(this.anchor);
      this.fill();
      this.look(by, false);
    }
    /** Where the window begins for a character: a little above its line, or at the start of its section or page. */
    topFor(place, { content }) {
      const line = this.topOf(place);
      const top = this.tops[this.indexOf(place.section)];
      if (line === null || !content || place.character <= content.text.pastSpace(0)) return top;
      return content.isVertical ? line : line - pageRoom(this.host.look, this.host.size, "text").margin.y / 2;
    }
    look(by, holds) {
      this.sight = this.see();
      if (this.sight) this.hold(this.sight.start);
      if (this.sight && holds) this.anchor = this.sight.start;
      this.host.onSight(by);
    }
    onScroll() {
      if (Math.abs(this.scroller.scrollTop - this.own) < 1) return;
      this.own = NaN;
      this.pending = null;
      this.fill();
      this.saying ??= setTimeout(() => {
        this.saying = void 0;
        this.look("scroll", true);
        for (const sheet of this.sheets) this.host.onState(sheet);
      }, SAY_EVERY_MS);
    }
    get isAtEnd() {
      const { scrollTop, scrollHeight, clientHeight } = this.scroller;
      return scrollTop + clientHeight >= scrollHeight - 1;
    }
    moveBy(share2, by) {
      this.finishMove?.();
      const step = share2 > 0 ? 1 : -1;
      if (step === 1 ? this.isAtEnd : this.scroller.scrollTop <= 0) {
        const aside = this.beside(step);
        if (aside) return this.go(aside, "turn");
        if (by === "turn") this.host.onEdge(step === 1 ? "end" : "start");
        return;
      }
      const way = share2 * this.host.size.height;
      let done = 0;
      this.exact = this.scroller.scrollTop;
      const end = () => {
        this.finishMove = null;
        this.fill();
        this.look(by, true);
      };
      const paint = (part) => {
        this.scrollTo(this.exact + way * (part - done));
        done = part;
      };
      if (this.host.isStill) {
        paint(1);
        end();
      } else {
        this.finishMove = animate(TURN_MS, paint, end);
      }
    }
    /** The way on from a section that stands alone. */
    beside(step) {
      const [section] = this.sections;
      if (section.linear) return null;
      const next = this.host.book.beside(section.number, step);
      return next ? step === 1 ? { section: next.number, character: 0 } : { section: next.number, end: true } : null;
    }
    turn(step) {
      this.moveBy(step * TURN_STEP, "turn");
    }
    nudge(step) {
      this.moveBy(step * ARROW_STEP, "scroll");
      return true;
    }
    drag() {
    }
    release() {
    }
    // What is in sight
    get sheets() {
      const top = this.scroller.scrollTop;
      const first = this.indexAt(top + EDGE);
      const last = this.indexAt(top + this.host.size.height - 1);
      return this.sections.slice(first, last + 1).map((section) => this.host.sheet(section));
    }
    see() {
      const top = this.scroller.scrollTop;
      const bottom = top + this.host.size.height;
      const seen = this.sheets.filter(({ state }) => state === "ready");
      const starts = seen.flatMap((sheet) => {
        const { content, section: { number: section } } = sheet;
        const from = (top - this.tops[this.indexOf(section)]) / (content?.scale ?? 1);
        const character = content && this.startIn(content, from);
        return character === null ? [] : [{ section, character }];
      });
      const last = seen.at(-1);
      if (!last) return null;
      const ends = seen.flatMap((sheet) => {
        const { content, section: { number: section } } = sheet;
        const to = (bottom - this.tops[this.indexOf(section)]) / (content?.scale ?? 1);
        const character = content ? this.endIn(content, to) : 0;
        return character > 0 ? [{ section, character }] : [];
      });
      const end = ends.at(-1) ?? starts[0] ?? { section: last.section.number, character: 0 };
      const start = starts[0] ?? end;
      const { page } = this.roomOf(last);
      const box = { left: Math.floor((this.host.size.width - page.width) / 2), top: 0, width: page.width, height: this.host.size.height };
      const text = seen.map(({ content, section: { number } }) => content?.text.spoken(
        number === start.section ? start.character : 0,
        number === end.section ? end.character : number < end.section ? content.text.length : 0
      ) ?? "").filter((said) => said !== "").join("\n");
      return { start, end, pages: [{ start, end, text, box }] };
    }
    /** The first character of a section that is in sight below a height of it, or null when there is none. */
    startIn(content, from) {
      if (from <= 0) return 0;
      if (content.isVertical) return content.firstOnPage(Math.ceil(from / this.host.size.height - 0.5));
      return content.firstWhere(({ top, height }) => top >= from - 1 || height > PICTURE2 && top + height / 2 > from);
    }
    /** The end of what is in sight of a section above a height of it. */
    endIn(content, to) {
      const next = content.isVertical ? content.firstOnPage(Math.floor(to / this.host.size.height + 0.5)) : content.firstWhere(({ top, height }) => top + height > to + 1);
      return next ?? content.text.length;
    }
    areasOf(sheet) {
      const top = this.scroller.scrollTop - this.tops[this.indexOf(sheet.section.number)];
      const from = Math.max(0, top);
      const to = Math.min(sheet.size.height, top + this.host.size.height);
      return [{ left: 0, top: from, width: sheet.size.width, height: Math.max(0, to - from) }];
    }
    show(sheet, character) {
      const { section: { number: section }, content } = sheet;
      const index = this.indexOf(section);
      const box = sheet.laidFor === null ? null : content?.boxNear(character);
      if (!content || !box || index === -1) return this.go({ section, character }, "turn");
      const line = scaled(box, content.scale);
      const { height } = this.host.size;
      const { margin } = this.roomOf(sheet);
      const top = this.tops[index] + line.top - this.scroller.scrollTop;
      const by = top < margin.y ? top - margin.y : Math.max(0, top + line.height + margin.y - height);
      if (by === 0) return;
      this.scrollTo(this.scroller.scrollTop + by);
      this.fill();
      this.look("scroll", true);
    }
    // Changes
    relay() {
      this.heights.clear();
      const kept = this.pending ?? (this.anchor && { goal: this.anchor, by: "layout" });
      if (kept) this.go(kept.goal, kept.by);
    }
    onSheet(sheet) {
      if (this.pending) return this.arrive();
      this.fill();
      if (!this.sheets.includes(sheet)) return;
      this.look("layout", false);
      this.host.onState(sheet);
    }
    /** A screen reader moves the frames within the scrolling text, which the browser does by itself. */
    mend() {
    }
    dispose() {
      this.listening.abort();
      clearTimeout(this.saying);
      this.finishMove?.();
      this.pending = null;
      this.scroller.remove();
    }
  };

  // src/ink.ts
  var CHOSEN_FIND_OPACITY = 0.28;
  function layer(styles = {}) {
    const element2 = document.createElement("div");
    Object.assign(element2.style, { position: "absolute", left: "0", top: "0", width: "100%", height: "100%", pointerEvents: "none" }, styles);
    return element2;
  }
  function at({ left, top, width, height }, styles, element2 = document.createElement("div")) {
    Object.assign(element2.style, {
      position: "absolute",
      left: `${left}px`,
      top: `${top}px`,
      width: `${width}px`,
      height: `${height}px`,
      boxSizing: "border-box"
    }, styles);
    return element2;
  }
  var Ink = class {
    layers;
    /** The larger pictures once more, above the filter that inverts the frame: a second filter would lose strong colors. */
    pictures = layer();
    paper = layer({ mixBlendMode: "multiply" });
    fills = layer();
    lines = layer();
    selection = layer();
    constructor() {
      this.layers = [this.pictures, this.paper, this.fills, this.lines, this.selection];
      for (const element2 of this.layers) element2.setAttribute("aria-hidden", "true");
    }
    move({ x, y }) {
      const transform = `translate(${-x}px, ${-y}px)`;
      for (const element2 of [this.pictures, this.fills, this.lines, this.selection]) element2.style.transform = transform;
    }
    /** Puts the section on its paper. A page with a fixed layout is one picture and stays as printed on the inverted one. */
    setPaper(section, frame, look, isFixed2) {
      const isInverted = look.paper === "inverted" && !isFixed2;
      this.paper.style.background = paperTint(look) ?? "none";
      frame.style.filter = isInverted ? INVERTED : "";
      this.pictures.replaceChildren(...(isInverted && section ? section.drawnPictures(look.size) : []).map((picture) => {
        const image = document.createElement("img");
        image.src = picture.address;
        image.alt = "";
        return at(picture.box, { objectFit: picture.fit, borderRadius: picture.radius, background: "#fff" }, image);
      }));
    }
    draw(section, marks2, look) {
      const inks2 = this.inksFor(section, look);
      const fills = [];
      const strokes = [];
      for (const { id, color, start, end } of marks2.highlights) {
        const boxes = this.boxesOf(section, start, end);
        const group = this.fill(boxes, inks2.fill(color));
        group.dataset.highlight = id;
        fills.push(group);
        strokes.push(...boxes.map((box) => this.underline(box, inks2.line(color), section.isVertical, id === marks2.chosen)));
      }
      for (const { start, end, chosen = false } of marks2.finds) {
        const boxes = this.boxesOf(section, start, end);
        if (chosen) fills.push(this.fill(boxes, { color: inks2.find, opacity: CHOSEN_FIND_OPACITY }));
        strokes.push(...boxes.map((box) => this.outline(box, inks2.find, inks2, chosen ? "chosenFind" : "find")));
      }
      this.fills.style.mixBlendMode = inks2.blend;
      this.fills.replaceChildren(...fills);
      this.lines.replaceChildren(...strokes);
    }
    drawSelection(section, { range, cursor }, look) {
      const inks2 = this.inksFor(section, look);
      const drawn = [];
      if (range) {
        const group = this.fill(this.boxesOf(section, range.start, range.end), inks2.selection);
        group.dataset.selection = "";
        drawn.push(group);
      }
      if (cursor) {
        const boxes = this.boxesOf(section, cursor.start, cursor.end);
        drawn.push(...boxes.map((box) => this.outline(box, inks2.cursor, inks2, "cursor")));
      }
      this.selection.replaceChildren(...drawn);
    }
    /** A page with a fixed layout stays as printed on inverted paper, and so do the colors on it. */
    inksFor(section, look) {
      return inksOf(section.layout?.kind === "fixed" ? { ...look, paper: "printed" } : look);
    }
    boxesOf(section, start, end) {
      return section.linesOf(start, end).map((line) => scaled(line, section.scale));
    }
    /** The lines of a passage, faded together, since their boxes can overlap. */
    fill(boxes, { color: background, opacity }) {
      const group = layer({ opacity: String(opacity) });
      group.append(...boxes.map((box) => at(box, { background, borderRadius: "2px" })));
      return group;
    }
    /** Below the words, or at the right of vertical ones. */
    underline(box, color, isVertical, isChosen) {
      const line = `2px solid ${color}`;
      return at(box, {
        [isVertical ? "borderRight" : "borderBottom"]: line,
        ...isChosen ? { outline: line } : {}
      });
    }
    outline(box, color, { edge }, name) {
      const width = name === "chosenFind" ? 3 : 2;
      const element2 = at(box, {
        outline: `${width}px solid ${color}`,
        outlineOffset: "1px",
        borderRadius: "2px",
        boxShadow: `0 0 0 1px ${edge}, 0 0 0 ${width + 2}px ${edge}`
      });
      element2.dataset[name] = "";
      return element2;
    }
  };

  // src/notices.ts
  var WORDS = { share: 0.9, least: 15, most: 28 };
  var BUTTON = { mouse: 32, finger: 44 };
  function styled(name, styles) {
    const element2 = document.createElement(name);
    Object.assign(element2.style, { boxSizing: "border-box", margin: "0" }, styles);
    return element2;
  }
  var Notices = class {
    layer = styled("div", { position: "absolute", left: "0", top: "0", width: "100%", height: "100%", pointerEvents: "none" });
    drawn = [];
    now = "";
    /** Draws them anew only when something about them has changed, so that a button keeps the focus. */
    draw(notices, look, paper) {
      const now = JSON.stringify([notices, look.size, look.simpleFont, paper]);
      if (now === this.now) return;
      this.now = now;
      const held = this.drawn.findIndex(({ button }) => button !== null && button === document.activeElement);
      this.drawn = notices.map((notice) => this.drawnOf(notice, look, paper));
      this.layer.replaceChildren(...this.drawn.map(({ place }) => place));
      this.drawn[held]?.button?.focus({ preventScroll: true });
    }
    drawnOf({ of, box, hasEdge, text, isName, retry }, look, paper) {
      const place = styled("div", {
        position: "absolute",
        left: `${box.left}px`,
        top: `${box.top}px`,
        width: `${box.width}px`,
        height: `${box.height}px`,
        display: "flex",
        alignItems: "center",
        justifyContent: "center",
        overflow: "hidden",
        // Seen on the white paper of the engine and on any color of a publisher.
        border: hasEdge ? "1px solid rgb(128 128 128 / 0.6)" : "0"
      });
      const size = Math.round(clamp(look.size * WORDS.share, WORDS.least, WORDS.most));
      const card = styled("div", {
        display: "flex",
        flexDirection: "column",
        alignItems: "center",
        gap: "8px",
        maxWidth: "100%",
        maxHeight: "100%",
        padding: "8px 12px",
        background: paper,
        color: "#4a4a4a",
        font: `${size}px/1.4 ${look.simpleFont ?? "system-ui, sans-serif"}`,
        textAlign: "center"
      });
      if (text !== "") {
        const words = styled("div", { minHeight: "0", overflow: "hidden", overflowWrap: "anywhere" });
        words.textContent = text;
        if (isName) words.setAttribute("aria-hidden", "true");
        card.append(words);
      }
      const button = retry && this.buttonOf(retry);
      if (button) card.append(button);
      if (card.childElementCount > 0) place.append(card);
      return { of, box, place, button };
    }
    buttonOf({ label, name, run }) {
      const height = matchMedia("(pointer: coarse)").matches ? BUTTON.finger : BUTTON.mouse;
      const button = styled("button", {
        flex: "none",
        minHeight: `${height}px`,
        padding: "0 16px",
        border: "1px solid #767676",
        borderRadius: "6px",
        background: "none",
        color: "#1a1a1a",
        font: "inherit"
      });
      button.type = "button";
      button.dataset.retry = "";
      button.textContent = label;
      if (name !== "") button.setAttribute("aria-label", `${label}, ${name}`);
      button.addEventListener("click", run);
      return button;
    }
    /** Moves them with the content. What is out of the window takes no focus, which would scroll to it. */
    move({ x, y }, window2) {
      this.layer.style.transform = `translate(${-x}px, ${-y}px)`;
      for (const { box, place } of this.drawn) {
        place.style.visibility = overlaps(box, { left: x, top: y, ...window2 }) ? "" : "hidden";
      }
    }
    /** What became of the pictures that the notices in sight are about, each with its number among them. */
    inSight(window2) {
      return this.drawn.flatMap(({ of, place }, index) => of && place.style.visibility === "" && overlaps(place.getBoundingClientRect(), window2) ? [{ ...of, index }] : []);
    }
    /** The button at a point of the window of the browser. */
    buttonAt({ x, y }) {
      return this.drawn.find(({ button }) => {
        const box = button?.getBoundingClientRect();
        return box && x >= box.left && x <= box.right && y >= box.top && y <= box.bottom;
      })?.button ?? null;
    }
  };

  // src/fitting.ts
  var ZOOM_ROUNDS = 4;
  var MANY_LEAVES = 1e4;
  var PLATE_GROWTH = 3;
  var PLACE = { widest: 20, flat: 0.6, lowest: 8, highest: 0.5 };
  var knowsBreaks = () => CSS.supports("break-before", "column");
  var NEAR_BEHIND = 200;
  var CONTENT = "img, svg, math, hr";
  function put(element2, styles) {
    for (const [property, value] of Object.entries(styles)) element2.style.setProperty(property, value, "important");
  }
  var Fitting = class {
    /** The picture that is all of the section, if it is one. */
    plate;
    view;
    body;
    /** What holds the paragraphs: the body, or the box in it that keeps the direction of the text. */
    box;
    images;
    /** What a page shows as a whole. */
    pictures;
    text;
    tables;
    /** The boxes that a browser may not divide between two pages. */
    solid;
    /** What is placed beside the text, at the height of the words that it belongs to. */
    placed;
    hasManyLeaves;
    isVertical;
    /** The style attributes of the publisher that give way to a page, to be put back before the next layout. */
    former = /* @__PURE__ */ new Map();
    /** The breaks that the last layout made before headings. */
    breaks = [];
    constructor(document2, box, text, { hasSolid, hasBreaks, placed }, isVertical) {
      this.view = document2.defaultView;
      this.body = document2.body;
      this.box = box;
      this.isVertical = isVertical;
      this.hasManyLeaves = text.leaves.length > MANY_LEAVES;
      this.images = [...document2.images];
      this.pictures = [...document2.querySelectorAll("img, svg:not(svg svg), video")];
      this.text = text;
      this.tables = [...document2.querySelectorAll("table")].filter((table) => !table.parentElement?.closest("table"));
      this.solid = hasSolid ? [...this.body.querySelectorAll("*")].filter((element2) => SOLID.test(this.view.getComputedStyle(element2).display)) : [...document2.querySelectorAll("table")];
      if (hasBreaks && !knowsBreaks()) this.makeBreaks();
      this.placed = placed.flatMap((selector) => {
        try {
          return [...document2.querySelectorAll(selector)];
        } catch {
          return [];
        }
      });
      const [leaf, ...others] = text.leaves.filter(({ node }) => !isText(node));
      const isPlate = leaf && others.length === 0 && text.passage(0, text.length) === "";
      this.plate = isPlate ? leaf.node : null;
    }
    /**
     * A page break where the browser has none for columns. A box as high as a page, which may not be divided, goes to the next
     * one unless it stands at the top already, and its margin takes the text there along.
     */
    makeBreak() {
      const page = `100 * var(${this.isVertical ? "--book-width" : "--book-height"})`;
      const box = this.body.ownerDocument.createElementNS(this.body.namespaceURI, "div");
      put(box, {
        "display": "block",
        "break-inside": "avoid",
        "block-size": `calc(${page})`,
        "margin": "0",
        "margin-block-end": `calc(-1 * ${page})`,
        "padding": "0",
        "border": "0"
      });
      box.setAttribute("aria-hidden", "true");
      return box;
    }
    /** Makes the page breaks of the publisher. */
    makeBreaks() {
      for (const element2 of [...this.body.querySelectorAll("*")]) {
        const { breakBefore, breakAfter, display } = this.view.getComputedStyle(element2);
        if (display.startsWith("table-") || display === "inline") continue;
        if (isBreak(breakBefore)) this.outermost(element2, "previousSibling")?.before(this.makeBreak());
        if (isBreak(breakAfter)) this.outermost(element2, "nextSibling")?.after(this.makeBreak());
      }
    }
    /**
     * The largest box that begins, or ends, with an element. A break before a chapter's heading is one before the chapter, whose
     * own space would otherwise stay on the page before. Null when nothing of the section stands on that side.
     */
    outermost(element2, side) {
      const hasContent = (node) => (node.textContent ?? "").trim() !== "" || node instanceof this.view.Element && (node.matches(CONTENT) || node.querySelector(CONTENT) !== null);
      let box = element2;
      for (; ; ) {
        for (let node = box[side]; node; node = node[side]) if (hasContent(node)) return box;
        if (!box.parentElement || box.parentElement === this.body) return null;
        box = box.parentElement;
      }
    }
    /**
     * @param room of the text on a page
     * @param page the width of a page, or null where the text is not divided
     * @param missing the pictures that are on their way or have failed
     * @param size of the text
     */
    fit(room, page, missing, size) {
      this.restore();
      this.fitPlate(room, missing);
      this.fitPictures();
      this.keepPlaces(room, missing, size);
      this.fitTables(this.isVertical ? room.height : room.width);
      if (page === null) return;
      if (!this.isVertical) {
        this.openTallBoxes(room.height);
        this.placeBesideText(page);
        this.keepHeadings(page);
      }
      this.keepWhole();
    }
    /**
     * WebKit keeps a picture on one page, and the lines of a table that goes on over pages, when it lays a section out for the
     * first time. When it does so again, for another size or window, it can leave the first lines of the picture on the page
     * before, and a line of the table in the margin below it. Then the section is laid out from the start.
     */
    keepWhole() {
      if (![...this.pictures, ...this.tables].some((element2) => element2.getClientRects().length > 1)) return;
      const style = this.body.getAttribute("style");
      put(this.body, { display: "none" });
      this.body.getBoundingClientRect();
      if (style === null) this.body.removeAttribute("style");
      else this.body.setAttribute("style", style);
    }
    /**
     * Keeps headings on the page of their text, which Chromium does by itself. Some that follow one another go to the next
     * page together. A title that has a page for itself stays, and so does a heading before a picture or a box that needs a
     * whole one.
     */
    keepHeadings(page) {
      const headings = [...this.body.querySelectorAll("h1, h2, h3, h4, h5, h6")];
      const pageOf = ({ left, width }) => Math.floor((left + this.view.scrollX + width / 2) / page);
      const stands = (heading) => {
        const [own, next] = [[...heading.getClientRects()].at(-1), this.boxBehind(heading)];
        return !own || own.height === 0 || next === null || pageOf(own) === pageOf(next);
      };
      const follows = (index) => index > 0 && this.text.slice(this.text.endOf(headings[index - 1]), this.text.placeOf(headings[index])).trim() === "";
      headings.forEach((heading, index) => {
        if (stands(heading)) return;
        let first = index;
        while (follows(first)) first--;
        const box = this.outermost(headings[first], "previousSibling");
        if (!(box instanceof this.view.HTMLElement)) return;
        const takeBack = this.breakBefore(box);
        if (!stands(heading)) takeBack();
      });
    }
    /** Lets a box begin a page until the next layout, and answers how to take that back. */
    breakBefore(box) {
      if (!knowsBreaks()) {
        const made = this.makeBreak();
        box.before(made);
        this.breaks.push(made);
        return () => made.remove();
      }
      const before = [box.style.getPropertyValue("break-before"), box.style.getPropertyPriority("break-before")];
      this.lend(box, { "break-before": "column" });
      return () => box.style.setProperty("break-before", ...before);
    }
    /** The first box of what follows an element. */
    boxBehind(element2) {
      const end = this.text.endOf(element2);
      for (const leaf of this.text.leavesOf(end, end + NEAR_BEHIND)) {
        const box = [...this.text.rangeIn(leaf, leaf.start, leaf.end).getClientRects()].find(({ width, height }) => width > 0 && height > 0);
        if (box) return box;
      }
      return null;
    }
    restore() {
      for (const [element2, style] of this.former) {
        if (style === null) element2.removeAttribute("style");
        else element2.setAttribute("style", style);
      }
      this.former.clear();
      this.breaks.splice(0).forEach((made) => made.remove());
    }
    lend(element2, styles) {
      if (!this.former.has(element2)) this.former.set(element2, element2.getAttribute("style"));
      put(element2, styles);
    }
    /** The picture of a plate fills the page, whatever boxes stand around it. What these draw would stand beside it as a frame. */
    fitPlate(room, missing) {
      const picture = this.plate;
      const own = picture && (this.ownSize(picture) ?? (missing.includes(picture) ? room : null));
      if (!picture || !own) return;
      const scale = Math.min(room.width / own.width, room.height / own.height, PLATE_GROWTH);
      for (let holder = picture.parentElement; holder && holder !== this.body; holder = holder.parentElement) {
        this.lend(holder, {
          "display": "block",
          "position": "static",
          "float": "none",
          "width": "auto",
          "height": "auto",
          "min-height": "0",
          "max-width": "none",
          "margin": "0",
          "padding": "0",
          "border": "0",
          "background": "none",
          "box-shadow": "none",
          "transform": "none"
        });
      }
      const height = own.height * scale;
      this.lend(picture, {
        "display": "block",
        "position": "static",
        "float": "none",
        "box-sizing": "border-box",
        "width": `${Math.floor(own.width * scale)}px`,
        "height": `${Math.floor(height)}px`,
        "margin": `${Math.floor((room.height - height) / 2)}px auto 0`,
        "padding": "0"
      });
    }
    ownSize(picture) {
      if ("naturalWidth" in picture) {
        const { naturalWidth, naturalHeight } = picture;
        return naturalWidth > 0 && naturalHeight > 0 ? { width: naturalWidth, height: naturalHeight } : null;
      }
      const box = picture.viewBox?.baseVal;
      return box && box.width > 0 && box.height > 0 ? { width: box.width, height: box.height } : null;
    }
    /** A picture that the page makes narrower keeps its proportions, also where its height is set. */
    fitPictures() {
      if (this.plate) return;
      const flattened = this.images.filter(({ naturalWidth, naturalHeight, clientWidth, clientHeight }) => naturalWidth > 0 && clientHeight > 0 && clientWidth / clientHeight < naturalWidth / naturalHeight * 0.98);
      for (const image of flattened) this.lend(image, { height: "auto" });
    }
    /** Gives a picture that is not there the place that it will have, so that the words below it stay where they are. */
    keepPlaces(room, missing, size) {
      if (this.plate) return;
      const places = this.images.filter((image) => missing.includes(image)).map((image) => ({ image, set: this.setSize(image) }));
      for (const { image, set } of places) {
        const isKnown = set.width > 0 && set.height > 0;
        if (set.height > 0 ? !isKnown || set.height < LINES_OF_A_SIGN * size : !this.standsAlone(image)) continue;
        const width = set.width || Math.min(room.width, PLACE.widest * size);
        const height = set.height || Math.max(PLACE.lowest * size, Math.min(width * PLACE.flat, room.height * PLACE.highest));
        this.lend(image, { display: isKnown ? "inline-block" : "block", width: `${width}px`, height: `${height}px`, ...isKnown ? {} : { "margin-inline": "auto" } });
      }
    }
    /** The size that the publisher sets for a picture, or 0 where it follows from the file. Browsers measure its name instead once it has failed. */
    setSize(image) {
      const twin = image.ownerDocument.createElementNS(image.namespaceURI, "img");
      for (const { namespaceURI, name, value } of image.attributes) {
        if (!["src", "srcset", "alt", "id"].includes(name)) twin.setAttributeNS(namespaceURI, name, value);
      }
      twin.style.setProperty("display", "inline-block", "important");
      image.after(twin);
      const { width, height } = twin.getBoundingClientRect();
      twin.remove();
      return { width, height };
    }
    /** Whether no words stand in the same paragraph. */
    standsAlone(image) {
      const { start, end } = this.text.paragraphOf(this.text.placeOf(image));
      return this.text.passage(start, end) === "";
    }
    /** Makes tables smaller that are wider than the page. Browsers reckon their width anew at each zoom, so it is tried. */
    fitTables(room) {
      const widthOf = (table) => Math.max(1, ...[...table.getClientRects()].map(({ width, height }) => this.isVertical ? height : width));
      const zoomTo = (table, zoom) => this.lend(table, { zoom: String(zoom) });
      const rounds = this.hasManyLeaves ? 0 : ZOOM_ROUNDS;
      let open = this.tables.map((table) => ({ table, low: room / widthOf(table), high: 1 })).filter(({ low }) => low < 0.999);
      open.forEach(({ table, low }) => zoomTo(table, low));
      open = open.filter(({ table }) => widthOf(table) < room * 0.95);
      for (let round = 0; round < rounds && open.length > 0; round++) {
        open.forEach(({ table, low, high }) => zoomTo(table, (low + high) / 2));
        open = open.map(({ table, low, high }) => widthOf(table) <= room + 1 ? { table, low: (low + high) / 2, high } : { table, low, high: (low + high) / 2 });
      }
      open.forEach(({ table, low }) => zoomTo(table, low));
    }
    /**
     * Opens boxes that are higher than a page and stand on one all the same, where their end would be cut off. No browser
     * divides an `inline-block`, and Firefox divides no table and no grid either.
     */
    openTallBoxes(height) {
      const isTall = (element2) => [...element2.getClientRects()].some((box) => box.height > height + 1);
      for (const element2 of this.solid.filter(isTall)) {
        const { display } = this.view.getComputedStyle(element2);
        if (display === "table") this.openTable(element2);
        else if (/^inline-|grid|table-cell/.test(display)) this.lend(element2, { display: "block", width: "auto" });
      }
    }
    /**
     * Ties what stands beside the text to the paragraph that it belongs to. Firefox reckons its height from the start of the
     * section and forgets the space that is left at the end of each page, so it would slip further with each of them.
     */
    placeBesideText(page) {
      const { scrollX } = this.view;
      const ties = this.placed.flatMap((element2) => {
        let holder = element2.parentElement;
        while (holder && this.view.getComputedStyle(holder).display.startsWith("inline")) holder = holder.parentElement;
        if (!holder || holder === this.box || element2.offsetParent !== this.body) return [];
        const { position, left } = this.view.getComputedStyle(element2);
        const [box] = holder.getClientRects();
        const aside = parseFloat(left);
        if (position !== "absolute" || !box || !(aside >= 0)) return [];
        const inside = ((box.left + scrollX) % page + page) % page + holder.clientLeft;
        return [{ element: element2, holder, left: aside - inside }];
      });
      if (ties.length === 0) return;
      for (const { element: element2, holder, left } of ties) {
        this.lend(holder, { position: "relative" });
        this.lend(element2, { left: `${left}px`, right: "auto", position: "static" });
      }
      this.body.getBoundingClientRect();
      for (const { element: element2 } of ties) this.lend(element2, { position: "absolute" });
    }
    /** Makes a table of rows that keep the widths of their cells, since a browser divides the space between those. */
    openTable(table) {
      const zoom = Number(table.style.zoom) || 1;
      const displayOf = (element2) => this.view.getComputedStyle(element2).display;
      const groups = [table];
      const rows = [];
      const visit = (holder) => {
        for (const child of holder.children) {
          const display = displayOf(child);
          if (display === "table-row") {
            let end = table.getBoundingClientRect().left;
            const cells = [...child.children].map((cell) => {
              const { left, width } = cell.getBoundingClientRect();
              const before = Math.max(0, left - end);
              end = left + width;
              return { cell, width: width / zoom, before: before / zoom };
            });
            rows.push({ row: child, cells });
          } else if (display.endsWith("-group")) {
            groups.push(child);
            visit(child);
          }
        }
      };
      visit(table);
      for (const group of groups) this.lend(group, { display: "block" });
      for (const { row, cells } of rows) {
        this.lend(row, { display: cells.length === 1 ? "block" : "flex" });
        for (const { cell, width, before } of cells) {
          this.lend(cell, {
            "display": "block",
            "box-sizing": "border-box",
            "width": `${width}px`,
            "flex": `0 0 ${width}px`,
            "margin-left": `${before}px`
          });
        }
      }
    }
  };

  // src/words.ts
  var SPACE = /^\s+$/u;
  var OPENING = new RegExp("^\\p{Ps}", "u");
  var PICTURE3 = "￼";
  function segmenterFor(language) {
    try {
      return new Intl.Segmenter(language ?? void 0, { granularity: "word" });
    } catch {
      return new Intl.Segmenter(void 0, { granularity: "word" });
    }
  }
  var SectionWords = class {
    text;
    segmenter;
    paragraphs = /* @__PURE__ */ new Map();
    constructor(text, language) {
      this.text = text;
      this.segmenter = segmenterFor(language);
    }
    /** The word that holds a character, or the first one behind it. */
    from(character) {
      const word = this.at(character);
      return word && word.end > character ? word : this.next({ start: character, end: character });
    }
    /** The word that holds a character, or the last one before it. */
    upTo(character) {
      const word = this.at(character);
      return word && word.start <= character ? word : this.previous({ start: character, end: character });
    }
    /** The word that holds a character, or one beside it in its paragraph. */
    at(character) {
      const words = this.inParagraph(character);
      return words[firstIndex(0, words.length, (index) => words[index].end > character)] ?? words.at(-1) ?? null;
    }
    next({ end }) {
      for (let from = end; from < this.text.length; ) {
        const found = this.inParagraph(from).find(({ start }) => start >= end);
        if (found) return found;
        from = this.text.paragraphOf(from).end;
      }
      return null;
    }
    previous({ start }) {
      for (let from = start - 1; from >= 0; ) {
        const found = this.inParagraph(from).findLast(({ end }) => end <= start);
        if (found) return found;
        from = this.text.paragraphOf(from).start - 1;
      }
      return null;
    }
    inParagraph(character) {
      const { start, end } = this.text.paragraphOf(character);
      const known = this.paragraphs.get(start);
      if (known) return known;
      const words = this.divide(this.text.slice(start, end), start);
      this.paragraphs.set(start, words);
      return words;
    }
    divide(paragraph, offset) {
      const words = [];
      let at2 = offset;
      let begun = null;
      let hasLetters = false;
      const finish = () => {
        if (begun !== null) words.push({ start: begun, end: at2 });
        begun = null;
        hasLetters = false;
      };
      for (const { segment, isWordLike } of this.segmenter.segment(paragraph)) {
        const isApart = SPACE.test(segment) || segment === PICTURE3;
        if (isApart || hasLetters && (isWordLike || OPENING.test(segment))) finish();
        if (!isApart) {
          begun ??= at2;
          hasLetters ||= isWordLike === true;
        }
        at2 += [...segment].length;
      }
      finish();
      return words;
    }
  };

  // src/section-document.ts
  var XHTML2 = "http://www.w3.org/1999/xhtml";
  var TEXT_BOX = "baander-text";
  var GAP = { x: 8, y: 5 };
  var PROBE = 6;
  var LIGHT = 200;
  function hundredths({ width, height }) {
    return { "--book-width": `${width / 100}px`, "--book-height": `${height / 100}px` };
  }
  function facesFor(list) {
    const families = list.split(",").map((family) => family.trim().replace(/^["']|["']$/g, "").toLowerCase());
    const faces = [];
    for (const sheet of document.styleSheets) {
      let rules;
      try {
        rules = sheet.cssRules;
      } catch {
        continue;
      }
      for (const rule of rules) {
        if (!(rule instanceof CSSFontFaceRule)) continue;
        const family = rule.style.getPropertyValue("font-family").replace(/^["']|["']$/g, "").toLowerCase();
        if (!families.includes(family)) continue;
        faces.push(rule.cssText.replace(/url\((["']?)(.*?)\1\)/g, (_, _quote, address) => `url(${JSON.stringify(new URL(address, sheet.href ?? document.baseURI).href)})`));
      }
    }
    return faces.join("\n");
  }
  var SectionDocument = class {
    text;
    words;
    links;
    pictures;
    isVertical;
    /** Whether the next page lies at the left, as in every section of a book from right to left, whatever its language. */
    turnsLeft;
    layout = null;
    /** The number of pages, or 1 in one long page. */
    pages = 1;
    document;
    section;
    view;
    root;
    body;
    style;
    /** Lets the document scroll to the end of its last page. */
    reach;
    /** What the publisher sets for the text, before the engine sets it for the pages. */
    writing;
    fitting;
    constructor(document2, section, language, rightToLeft, onPicture) {
      this.document = document2;
      this.section = section;
      this.view = document2.defaultView;
      this.root = document2.documentElement;
      this.body = document2.body;
      this.text = new SectionText(this.body);
      this.words = new SectionWords(this.text, this.body.closest("[lang]")?.getAttribute("lang") || language);
      this.links = new SectionLinks(document2, section.number);
      this.pictures = new SectionPictures(document2, onPicture);
      this.reach = document2.createElementNS(XHTML2, "div");
      this.style = document2.createElementNS(XHTML2, "style");
      const { writingMode, direction } = this.view.getComputedStyle(this.body);
      this.writing = { mode: writingMode, direction };
      this.isVertical = section.fixedSize === null && writingMode !== "horizontal-tb";
      this.turnsLeft = rightToLeft && !this.isVertical && section.fixedSize === null;
      const traits = section.fixedSize ? { hasSolid: false, hasBreaks: false, placed: [] } : freePages(document2);
      if (section.fixedSize === null && !this.isVertical && this.readsLeft !== this.turnsLeft) this.keepDirection();
      this.fitting = new Fitting(document2, this.body.querySelector(`:scope > ${TEXT_BOX}`) ?? this.body, this.text, traits, this.isVertical);
      if (section.fixedSize) {
        this.style.textContent = `body { margin: 0 } ${WITHOUT_SIGNS}`;
        document2.head.prepend(this.style);
      } else {
        document2.head.append(this.style);
      }
      put(this.reach, { position: "absolute", top: "0", left: "0", width: "1px", height: "1px", visibility: "hidden" });
      this.reach.setAttribute("aria-hidden", "true");
      this.root.append(this.reach);
    }
    // Layout
    /**
     * Puts the text into a box of its own, which keeps the direction of its lines. Browsers take the direction of the columns
     * from the body, and there it has to be the one in which the book turns.
     */
    keepDirection() {
      const box = this.document.createElementNS(XHTML2, TEXT_BOX);
      box.append(...this.body.childNodes);
      this.body.append(box);
      put(box, { "all": "unset", "display": "block", "direction": this.writing.direction });
      reachInto(this.document, TEXT_BOX);
    }
    layPages(room, look) {
      const { turnsLeft } = this;
      this.layout = { kind: "pages", room };
      this.dress(room, look, `${room.page.height}px`);
      put(this.reach, { top: "0", left: "0", right: "auto" });
      const [size, page] = this.isVertical ? [this.root.scrollHeight, room.page.height] : [this.root.scrollWidth, room.page.width];
      this.pages = Math.max(1, Math.min(Math.ceil((size - 1) / page), this.lastPage() + 1));
      const end = Math.ceil(this.pages / room.shown) * room.shown * page - 1;
      const far = `${end}px`;
      put(this.reach, this.isVertical ? { top: far } : turnsLeft ? { left: "auto", right: far } : { left: far });
    }
    /** Lays the text out as one long page and answers its height. Vertical text has its pages below one another. */
    layStrip(room, look) {
      if (this.isVertical) {
        this.layPages(room, look);
        return this.pages * room.page.height;
      }
      this.layout = { kind: "strip", room };
      this.dress(room, look, "auto");
      put(this.reach, { top: "0", left: "0", right: "auto" });
      this.pages = 1;
      return Math.ceil(this.root.getBoundingClientRect().height);
    }
    layFixed(size, scale) {
      this.layout = { kind: "fixed", size, scale };
      this.pages = 1;
      put(this.root, {
        ...hundredths(size),
        "width": `${size.width}px`,
        "height": `${size.height}px`,
        "margin": "0",
        "overflow": "hidden",
        "scroll-behavior": "auto"
      });
    }
    dress(room, look, height) {
      const { page, margin, shown } = room;
      const direction = this.isVertical ? this.writing.direction : this.turnsLeft ? "rtl" : "ltr";
      const text = { width: page.width - 2 * margin.x, height: page.height - margin.y - margin.below };
      const isPaged = height !== "auto";
      const style = sectionStyle(look, this.isVertical ? Infinity : text.width) + (look.simple && look.simpleFont ? facesFor(look.simpleFont) : "");
      if (this.style.textContent !== style) this.style.textContent = style;
      put(this.root, {
        ...hundredths(text),
        "display": "block",
        "position": "static",
        "float": "none",
        "transform": "none",
        "box-sizing": "border-box",
        "width": `${page.width * shown}px`,
        "height": height,
        "min-width": "0",
        "max-width": "none",
        "min-height": "0",
        "max-height": "none",
        "margin": "0",
        "border": "0",
        "padding": this.isVertical ? `0 ${margin.x}px` : `${margin.y}px 0 ${margin.below}px`,
        "columns": "auto",
        // A column is a whole page, and the body has the margins beside the lines in each of them. What a book places by the
        // width of the page is then measured by the page.
        "column-width": isPaged ? `${this.isVertical ? page.height : page.width}px` : "auto",
        "column-gap": "0",
        "column-fill": "auto",
        "column-rule": "none",
        "overflow": "hidden",
        "scroll-behavior": "auto",
        "font-size": `${look.size}px`,
        "-webkit-text-size-adjust": "none",
        "writing-mode": this.writing.mode,
        "direction": direction
      });
      put(this.body, {
        "display": "block",
        // What a book places beside its text, such as the number of a note, then stands on the page of that text.
        "position": "relative",
        "inset": "auto",
        "float": "none",
        "transform": "none",
        "width": "auto",
        "height": "auto",
        "min-width": "0",
        "max-width": "none",
        "min-height": "0",
        "max-height": "none",
        "margin": "0",
        "padding": this.isVertical ? `${margin.y}px 0 ${margin.below}px` : `0 ${margin.x}px`,
        "box-sizing": "border-box",
        "columns": "auto",
        "overflow": "visible",
        "direction": direction
      });
      this.fitting.fit(text, isPaged ? page.width : null, this.pictures.missing.map(({ element: element2 }) => element2), look.size);
    }
    get kind() {
      return this.isVertical ? "vertical" : this.fitting.plate ? "plate" : "text";
    }
    /** The last page that shows something: empty boxes at the end would leave blank pages behind it. */
    lastPage() {
      let last = 0;
      let seen = 0;
      for (let index = this.text.leaves.length - 1; index >= 0 && seen < 12; index--) {
        const box = this.lastBoxOf(this.text.leaves[index]);
        if (!box) continue;
        last = Math.max(last, this.pageOf(box));
        seen++;
      }
      return last;
    }
    // Places in the document. Boxes are in the coordinates of its content, which scrolling does not change.
    get offset() {
      return { x: this.view.scrollX, y: this.view.scrollY };
    }
    rects(leaf, start, end) {
      return [...this.text.rangeIn(leaf, start, end).getClientRects()].filter(({ width, height }) => width > 0 && height > 0).map((box) => moved(box, this.offset));
    }
    lastBoxOf(leaf) {
      return this.rects(leaf, leaf.start, leaf.end).at(-1) ?? null;
    }
    boxOf(character) {
      const leaf = this.text.leafOf(character);
      return leaf && (this.rects(leaf, character, character + 1)[0] ?? null);
    }
    /** The page of a box, from 0. In one long page every box is on page 0. */
    pageOf(box) {
      if (this.layout?.kind !== "pages") return 0;
      const { page, shown } = this.layout.room;
      const { x, y } = middleOf(box);
      if (this.isVertical) return Math.floor(y / page.height);
      return Math.floor((this.turnsLeft ? page.width * shown - x : x) / page.width);
    }
    /** Whether the lines run from right to left. */
    get readsLeft() {
      return this.writing.direction === "rtl";
    }
    /** The first character whose box `isThere`, when that is so for all behind it; null when there is none. */
    firstWhere(isThere) {
      const { leaves } = this.text;
      const boxFrom = (index2) => {
        for (let at2 = index2; at2 < leaves.length; at2++) {
          const box = this.lastBoxOf(leaves[at2]);
          if (box) return { at: at2, box };
        }
        return null;
      };
      let index = firstIndex(0, leaves.length, (at2) => {
        const found = boxFrom(at2);
        return found === null || isThere(found.box);
      });
      index = boxFrom(index)?.at ?? leaves.length;
      if (index === leaves.length) return null;
      const { start, end } = leaves[index];
      const character = firstIndex(start, end - 1, (at2) => {
        for (let next = at2; next < end; next++) {
          const box = this.boxOf(next);
          if (box) return isThere(box);
        }
        return true;
      });
      return this.text.pastSpace(character);
    }
    firstOnPage(page) {
      return page <= 0 ? 0 : this.firstWhere((box) => this.pageOf(box) >= page);
    }
    /** Whether no character stands on some pages. */
    isBlank(page, count) {
      const first = this.firstOnPage(page);
      return first === null || first === this.firstOnPage(page + count);
    }
    /** The page that shows a character. What is hidden stands on the page of what follows it. */
    pageAt(character) {
      const box = this.boxNear(character);
      return box ? Math.min(this.pageOf(box), this.pages - 1) : character > 0 ? this.pages - 1 : 0;
    }
    /** The box of a character, or of the next one that is not hidden. */
    boxNear(character) {
      const own = this.boxOf(character);
      if (own) return own;
      const from = this.text.leafOf(character);
      if (!from) return null;
      for (let next = character + 1; next < from.end; next++) {
        const box = this.boxOf(next);
        if (box) return box;
      }
      for (const leaf of this.text.leavesOf(from.end, this.text.length)) {
        const [box] = this.rects(leaf, leaf.start, leaf.end);
        if (box) return box;
      }
      return null;
    }
    /** A box for each line of a passage. */
    linesOf(start, end) {
      const boxes = this.text.leavesOf(start, end).flatMap((leaf) => this.rects(leaf, Math.max(start, leaf.start), Math.min(end, leaf.end)));
      return linesOf(boxes, this.isVertical, (box) => this.pageOf(box));
    }
    // Points on the sheet, in the pixels of the window
    get scale() {
      return this.layout?.kind === "fixed" ? this.layout.scale : 1;
    }
    scrollTo({ x, y }) {
      this.view.scrollTo(x, y);
    }
    get scrolled() {
      return this.offset;
    }
    /** From the coordinates of the content to those of the sheet. */
    onSheet(box) {
      const { x, y } = this.offset;
      return scaled(moved(box, { x: -x, y: -y }), this.scale);
    }
    /** The character behind the point where a text cursor would stand. */
    characterAt({ x, y }) {
      const at2 = [x / this.scale, y / this.scale];
      if (this.document.caretPositionFromPoint) {
        const position = this.document.caretPositionFromPoint(...at2);
        return position && this.text.characterAt(position.offsetNode, position.offset);
      }
      const range = this.document.caretRangeFromPoint(...at2);
      return range && this.text.characterAt(range.startContainer, range.startOffset);
    }
    /** The word at a point, or beside it by `reach`, which a finger needs. */
    wordAt(point, reach = 0) {
      const character = this.characterAt(point);
      if (character === null) return null;
      const isNear = (word) => this.linesOf(word.start, word.end).some((line) => {
        const { x, y } = distanceTo(this.onSheet(line), point);
        return x <= Math.max(GAP.x, reach) && y <= Math.max(GAP.y, reach);
      });
      const words = [character, character - 1].filter((at2) => at2 >= 0 && at2 < this.text.length).flatMap((at2) => this.words.at(at2) ?? []);
      return words.find(isNear) ?? null;
    }
    /** The word nearest to a point in `area`, to which a selection reaches while the hand is anywhere. */
    wordNear({ x, y }, area) {
      const inside = {
        x: Math.max(area.left + 1, Math.min(x, area.left + area.width - 1)),
        y: Math.max(area.top + 1, Math.min(y, area.top + area.height - 1))
      };
      const steps = (this.isVertical ? area.width : area.height) / PROBE;
      for (let step = 0; step < steps; step++) {
        for (const way of step === 0 ? [0] : [-step, step]) {
          const probe = this.isVertical ? { x: inside.x + way * PROBE, y: inside.y } : { x: inside.x, y: inside.y + way * PROBE };
          const word = this.nearestInLine(probe);
          if (word) return word;
        }
      }
      return null;
    }
    nearestInLine(point) {
      const character = this.characterAt(point);
      if (character === null || character < 0) return null;
      const candidates = [character, character - 1].flatMap((at2) => this.words.at(Math.max(0, at2)) ?? []);
      const distances = candidates.map((word) => Math.min(...this.linesOf(word.start, word.end).map((line) => {
        const { x, y } = distanceTo(this.onSheet(line), point);
        const [along, across] = this.isVertical ? [y, x] : [x, y];
        return across <= PROBE ? along : Infinity;
      }), Infinity));
      const nearest = Math.min(...distances);
      return nearest === Infinity ? null : candidates[distances.indexOf(nearest)];
    }
    /** The link at a point, or beside it by `reach`: the number of a note is smaller than a finger. */
    linkAt({ x, y }, reach = 0) {
      const around2 = reach === 0 ? [[0, 0]] : [0, reach / 2, reach].flatMap((far) => [[0, 0], [far, 0], [-far, 0], [0, -far], [0, far], [far, -far], [-far, -far], [far, far], [-far, far]]);
      for (const [aside, below] of around2) {
        const element2 = this.document.elementFromPoint((x + aside) / this.scale, (y + below) / this.scale);
        const link = this.links.holding(element2);
        if (link) return link;
      }
      return null;
    }
    /** The picture or the table at a point, with how much narrower than its own width a table was made. */
    partAt({ x, y }) {
      const at2 = { x: x / this.scale, y: y / this.scale };
      const element2 = this.document.elementFromPoint(at2.x, at2.y);
      const picture = element2?.closest("img, svg, video");
      const found = picture ?? element2?.closest("table");
      if (!found || this.pictures.missing.some((missing) => found === missing.element)) return null;
      const boxes = [...found.getClientRects()];
      const own = boxes.find((box2) => {
        const away = distanceTo(box2, at2);
        return away.x === 0 && away.y === 0;
      }) ?? found.getBoundingClientRect();
      const box = scaled(own, this.scale);
      return { part: picture ? "picture" : "table", box, shrunk: picture ? 1 : Number(found.style.zoom) || 1 };
    }
    boxesOfLink({ element: element2 }) {
      return [...element2.getClientRects()].map((box) => scaled(box, this.scale));
    }
    elementNamed(id) {
      return this.document.getElementById(id);
    }
    /**
     * The larger pictures in the text, with where they stand. Those in a line of text are part of it. The caller draws them
     * outside of the frame, where its walls do not reach, so only files of the book are named.
     */
    drawnPictures(size) {
      return this.pictures.shown.flatMap(({ element: element2, address }) => {
        const box = element2.getBoundingClientRect();
        if (box.height < LINES_OF_A_SIGN * size || box.width === 0) return [];
        const { objectFit, borderTopLeftRadius: radius, ...style } = this.view.getComputedStyle(element2);
        const inner = (side) => parseFloat(style[`border${side}Width`] || "0") + parseFloat(style[`padding${side}`] || "0");
        const isImage2 = "naturalWidth" in element2;
        return [{
          address,
          box: moved({
            left: box.left + (isImage2 ? inner("Left") : 0),
            top: box.top + (isImage2 ? inner("Top") : 0),
            width: box.width - (isImage2 ? inner("Left") + inner("Right") : 0),
            height: box.height - (isImage2 ? inner("Top") + inner("Bottom") : 0)
          }, this.offset),
          fit: isImage2 ? objectFit : "contain",
          radius
        }];
      });
    }
    /** The larger pictures that are not there. For a small one in a line of text the browser shows its name. */
    missingPictures(size) {
      const { pictures: { missing }, layout } = this;
      const page = layout?.kind === "fixed" ? layout.size : null;
      return missing.flatMap((picture) => {
        const own = moved(picture.element.getBoundingClientRect(), this.offset);
        const isSeen = own.width > 0 && own.height >= LINES_OF_A_SIGN * size;
        if (!isSeen && !(page && missing.length === 1)) return [];
        const box = isSeen || !page ? own : { left: 0, top: 0, ...page };
        const isPage = this.fitting.plate !== null || page !== null && box.width * box.height > page.width * page.height / 2;
        return [{ picture, box: scaled(box, this.scale), isPage }];
      });
    }
    /** The color of the page where dark words can be read on it, and otherwise white. */
    get lightPaper() {
      for (const element2 of [this.body, this.root]) {
        const color = this.view.getComputedStyle(element2).backgroundColor;
        const [red, green, blue, alpha = 1] = (color.match(/[\d.]+/g) ?? []).map(Number);
        if (alpha === 1 && Math.min(red, green, blue) > LIGHT) return color;
      }
      return "#fff";
    }
    /** Whether the section is one picture, and that is there. */
    get hasPlate() {
      return this.fitting.plate !== null && this.pictures.missing.length === 0;
    }
    // What a screen reader does in the frame
    /** The link that the browser itself followed, whose address is then forgotten. */
    takeFollowed() {
      const link = this.links.named(this.view.location.hash);
      if (link) this.view.history.replaceState(null, "", this.view.location.pathname + this.view.location.search);
      return link;
    }
    /** Listens to presses in the document, where the browser lets a page do that in a frame without scripts. */
    listen(onPress) {
      this.document.addEventListener("click", (event) => {
        const link = this.links.holding(event.target);
        if (!link) return;
        event.preventDefault();
        onPress(link);
      });
    }
    get number() {
      return this.section.number;
    }
  };

  // src/sheet.ts
  var WAIT_IS_NAMED_AFTER_MS = 1e3;
  var PICTURES_WAIT_MS = 2e3;
  var LOOK_AGAIN_MS = 250;
  var NO_ANSWER_MS = 15e3;
  var GIVE_UP_MS2 = 45e3;
  var Sheet = class _Sheet {
    element = document.createElement("div");
    section;
    state = "loading";
    /** The document of the section once it is there. */
    content = null;
    /** The size of what is laid out, in the pixels of the window. */
    size = { width: 0, height: 0 };
    /** What the layout was made for, so that the same one is not made again. */
    laidFor = null;
    frame = document.createElement("iframe");
    ink = new Ink();
    notices = new Notices();
    /** Stands in the place of the picture that the section is, while that is on its way. */
    cover = document.createElement("img");
    events;
    book;
    begun = performance.now();
    looking;
    /** Whether the browser has everything that it asked for with the section. */
    isLoaded = false;
    /** What the last layout was made for, and where the text or the picture stands in it. */
    laid = null;
    awaitsFonts = false;
    scrolled = { x: 0, y: 0 };
    constructor(section, files, title, book, events) {
      this.section = section;
      this.events = events;
      this.book = book;
      Object.assign(this.element.style, { position: "absolute", overflow: "hidden", isolation: "isolate" });
      this.element.dataset.section = String(section.number);
      this.element.append(this.frame, this.notices.layer, this.cover, ...this.ink.layers);
      this.cover.alt = "";
      Object.assign(this.cover.style, { position: "absolute", display: "none", objectFit: "contain", pointerEvents: "none" });
      Object.assign(this.frame.style, {
        position: "absolute",
        left: "0",
        top: "0",
        border: "0",
        background: "#fff",
        colorScheme: "light",
        transformOrigin: "0 0"
      });
      this.frame.setAttribute("sandbox", "allow-same-origin");
      this.frame.title = title;
      this.frame.tabIndex = -1;
      this.frame.addEventListener("load", () => {
        this.isLoaded = true;
        this.onLoad();
      }, { once: true });
      this.keepLooking();
      this.frame.src = `${files}${section.number}.xhtml`;
    }
    get page() {
      const page = this.frame.contentDocument;
      const isSection = page?.contentType === "application/xhtml+xml" && page.body && !page.querySelector("parsererror");
      return isSection ? page : null;
    }
    /**
     * Looks after a section on its way, since not every end of it comes as an event: Firefox shows a page of its own for an
     * error without a body, says nothing and lets nobody look at it.
     */
    lookAfter() {
      if (!this.element.isConnected) return;
      if (this.state === "ready") return this.lookAtPictures();
      const passed = performance.now() - this.begun;
      const { contentDocument: inside } = this.frame;
      const hasBegun = inside !== null && inside.URL !== "about:blank";
      if (inside === null || passed > (hasBegun ? GIVE_UP_MS2 : NO_ANSWER_MS)) return this.fail();
      const { page } = this;
      const isReadable = passed > (this.isText ? PICTURES_WAIT_MS : WAIT_IS_NAMED_AFTER_MS) && page && page.readyState !== "loading" && [...page.querySelectorAll("link")].every((link) => link.sheet !== null);
      if (isReadable) this.onLoad();
      else this.sayWhatIsMissing();
    }
    /** Pictures move the words that flow around them, and no others. */
    get isText() {
      return this.section.fixedSize === null && this.section.length > 1;
    }
    /** What the section asks of its page. One that is a single character is a picture, as far as is known before it is there. */
    get kind() {
      return this.content?.kind ?? (this.section.length === 1 ? "plate" : "text");
    }
    /** Each picture that comes later moves the text below it. */
    lookAtPictures() {
      if (this.state !== "ready") return;
      const pictures = this.content?.pictures;
      if (pictures?.look()) this.change();
      else this.sayWhatIsMissing();
      if (this.isLoaded && !pictures?.areComing) this.stopLooking();
      else this.keepLooking();
    }
    change() {
      this.laidFor = null;
      this.events.onChange(this);
    }
    onLoad() {
      if (this.state === "failed") return;
      const { page } = this;
      if (!page) return this.fail();
      if (!this.content) {
        const { language, rightToLeft } = this.book;
        this.content = new SectionDocument(page, this.section, language, rightToLeft, () => this.lookAtPictures());
        if (_Sheet.hearsFrames(page)) this.content.listen((link) => this.events.onPress(this, link));
      }
      this.state = "ready";
      this.content.pictures.look();
      if (this.isLoaded && !this.content.pictures.areComing) this.stopLooking();
      this.change();
    }
    /** Fonts that come after the layout make other lines. */
    async awaitFonts() {
      const fonts = this.page?.fonts;
      if (fonts?.status !== "loading" || this.awaitsFonts) return;
      this.awaitsFonts = true;
      await fonts.ready;
      this.awaitsFonts = false;
      if (this.state === "ready") this.change();
    }
    fail() {
      this.state = "failed";
      this.stopLooking();
      this.events.onChange(this);
    }
    static hears = null;
    /** WebKit runs no listener in a frame without scripts, and says so in the console at each try. One try is enough. */
    static hearsFrames(page) {
      if (_Sheet.hears === null) {
        let heard = false;
        page.addEventListener("baander", () => {
          heard = true;
        }, { once: true });
        page.dispatchEvent(new Event("baander"));
        _Sheet.hears = heard;
      }
      return _Sheet.hears;
    }
    // Layout
    layPages(room, look) {
      const size = { width: room.page.width * room.shown, height: room.page.height };
      this.resize(size);
      this.content?.layPages(room, look);
      this.finish(look, this.placeIn(room));
    }
    layStrip(room, look) {
      this.resize({ width: room.page.width, height: this.size.height || room.page.height });
      const height = this.content?.layStrip(room, look);
      if (height !== void 0) this.resize({ width: room.page.width, height });
      this.finish(look, this.placeIn(room));
    }
    layFixed(own, scale, look) {
      this.resize({ width: own.width * scale, height: own.height * scale }, scale);
      this.content?.layFixed(own, scale);
      this.finish(look, { left: 0, top: 0, ...this.size });
    }
    resize(size, scale = 1) {
      this.size = size;
      Object.assign(this.element.style, { width: `${size.width}px`, height: `${size.height}px` });
      Object.assign(this.frame.style, {
        width: `${size.width / scale}px`,
        height: `${size.height / scale}px`,
        transform: scale === 1 ? "" : `scale(${scale})`
      });
    }
    /** The room of the text on the first pages in sight. */
    placeIn({ page, shown, margin }) {
      return { left: margin.x, top: margin.y, width: page.width * shown - 2 * margin.x, height: page.height - margin.y - margin.below };
    }
    finish(look, place) {
      this.laid = { look, place };
      this.scrollTo({ x: 0, y: 0 });
      this.awaitFonts().catch(() => void 0);
      this.ink.setPaper(this.content, this.frame, look, this.section.fixedSize !== null);
      this.notices.layer.style.filter = this.frame.style.filter;
      this.sayWhatIsMissing();
    }
    draw(marks2, look) {
      if (this.content) this.ink.draw(this.content, marks2, look);
    }
    drawSelection(selected, look) {
      if (this.content) this.ink.drawSelection(this.content, selected, look);
    }
    /** Moves the content below the sheet's edges, and what is drawn on it along. */
    scrollTo(point) {
      this.content?.scrollTo(point);
      this.scrolled = this.content?.scrolled ?? point;
      this.ink.move(this.scrolled);
      this.notices.move(this.scrolled, this.size);
    }
    // What is not there
    /** A small picture of what the section shows, for as long as that is on its way. */
    setCover(address) {
      if (address) this.cover.src = address;
      else this.cover.removeAttribute("src");
      this.sayWhatIsMissing();
    }
    sayWhatIsMissing() {
      if (!this.laid) return;
      const { look, place } = this.laid;
      const missing = this.content?.missingPictures(look.size) ?? [];
      const isComing = this.state === "loading";
      const covered = isComing ? place : missing.find(({ picture, isPage }) => isPage && picture.state === "loading")?.box;
      const hasCover = covered !== void 0 && this.cover.hasAttribute("src");
      Object.assign(this.cover.style, hasCover ? { display: "block", left: `${covered.left}px`, top: `${covered.top}px`, width: `${covered.width}px`, height: `${covered.height}px` } : { display: "none" });
      const isLong = performance.now() - this.begun > WAIT_IS_NAMED_AFTER_MS;
      const text = this.section.length === 1 ? this.book.wording.loadingPicture : this.book.wording.loadingPage;
      const notices = isComing ? isLong && !hasCover ? [{ of: null, box: place, hasEdge: false, text, isName: false, retry: null }] : [] : missing.flatMap((one) => this.noticeOf(one, isLong, hasCover) ?? []);
      this.notices.draw(notices, look, notices.length > 0 && this.content ? this.content.lightPaper : "#fff");
      this.notices.move(this.scrolled, this.size);
    }
    /** A page that is one picture says what became of it. Within the text the name of the picture does, in its place. */
    noticeOf({ picture, box, isPage }, isLong, hasCover) {
      const { wording } = this.book;
      const hasFailed = picture.state === "failed";
      if (!hasFailed && !isLong && picture.tries === 0) return null;
      const said = hasFailed ? wording.pictureFailed : isPage && !hasCover ? wording.loadingPicture : "";
      const isName = !isPage && picture.name !== "";
      return {
        of: { state: picture.state, tries: picture.tries },
        box,
        hasEdge: !isPage,
        text: isName ? picture.name : said,
        isName,
        retry: hasFailed ? { label: wording.retry, name: picture.name, run: () => this.events.onRetry(this, picture) } : null
      };
    }
    /** Loads pictures again that have failed: one, or all of the section. */
    retryPictures(one) {
      const failed = (one ? [one] : this.content?.pictures.missing ?? []).filter(({ state }) => state === "failed");
      if (this.state !== "ready" || failed.length === 0) return false;
      failed.forEach((picture) => picture.tryAgain());
      this.keepLooking();
      this.change();
      return true;
    }
    /** Whether a screen reader has scrolled the frame to something that it reads. */
    wasScrolled() {
      const now = this.content?.scrolled;
      const isMoved = now && (Math.abs(now.x - this.scrolled.x) > 2 || Math.abs(now.y - this.scrolled.y) > 2);
      return isMoved ? now : null;
    }
    keepLooking() {
      this.looking ??= setInterval(() => this.lookAfter(), LOOK_AGAIN_MS);
    }
    stopLooking() {
      clearInterval(this.looking);
      this.looking = void 0;
    }
    dispose() {
      this.stopLooking();
      this.state = "failed";
      this.element.remove();
    }
  };

  // src/word-cursor.ts
  var HORIZONTAL = {
    ArrowRight: "next",
    ArrowLeft: "previous",
    ArrowDown: "lineAfter",
    ArrowUp: "lineBefore",
    Home: "lineStart",
    End: "lineEnd"
  };
  var RIGHT_TO_LEFT = { ...HORIZONTAL, ArrowRight: "previous", ArrowLeft: "next" };
  var VERTICAL = {
    ...HORIZONTAL,
    ArrowDown: "next",
    ArrowUp: "previous",
    ArrowLeft: "lineAfter",
    ArrowRight: "lineBefore"
  };
  function moveOf(key, section) {
    const keys = section.isVertical ? VERTICAL : section.readsLeft ? RIGHT_TO_LEFT : HORIZONTAL;
    return Object.hasOwn(keys, key) ? keys[key] : null;
  }
  var goesOn = (move) => move === "next" || move === "lineAfter";
  function wordAfter(move, from, section) {
    const { words, isVertical } = section;
    if (move === "next") return words.next(from);
    if (move === "previous") return words.previous(from);
    const lineOf = (word) => section.linesOf(word.start, word.end)[0];
    const isSame = (one, other) => linesOf([one, other], isVertical, (box) => section.pageOf(box)).length === 1;
    const step = (word) => goesOn(move) || move === "lineEnd" ? words.next(word) : words.previous(word);
    const own = lineOf(from);
    if (!own) return step(from);
    let last = from;
    let next = step(from);
    while (next) {
      const line2 = lineOf(next);
      if (line2 && !isSame(own, line2)) break;
      if (line2) last = next;
      next = step(next);
    }
    if (move === "lineStart" || move === "lineEnd") return last;
    const line = next && lineOf(next);
    if (!next || !line) return null;
    const along = (box) => isVertical ? middleOf(box).y : middleOf(box).x;
    let nearest = next;
    let distance2 = Math.abs(along(line) - along(own));
    for (let word = step(next); word; word = step(word)) {
      const box = lineOf(word);
      if (!box) continue;
      if (!isSame(line, box)) break;
      const away = Math.abs(along(box) - along(own));
      if (away < distance2) [nearest, distance2] = [word, away];
    }
    return nearest;
  }

  // src/book-view.ts
  var FINGER_REACH = 16;
  var SURROUNDINGS = 32;
  var KNOB = 14;
  var HANDLE_REACH = 22;
  var WATCH_MS = 250;
  var ENGLISH = {
    loadingPage: "Loading the page…",
    loadingPicture: "Loading the picture…",
    pictureFailed: "This picture could not be loaded.",
    retry: "Retry"
  };
  var MODIFIERS = ["Shift", "Control", "Alt", "Meta"];
  function rangeOf({ anchor, head }) {
    return anchor && { start: Math.min(anchor.start, head.start), end: Math.max(anchor.end, head.end) };
  }
  var WORTH_ENLARGING = 1.1;
  var DOUBLE_PRESS_ZOOM = 2.5;
  var BookView = class {
    stage = document.createElement("div");
    book = new Book([], [], false);
    look = { flow: "pages", pages: "fitting", size: 18, margins: "normal", lines: "printed", paper: "printed", simple: false };
    size;
    element;
    tell;
    /** Takes the hands, because a browser may not say what they do in a frame that runs nothing. */
    layer = document.createElement("div");
    handles;
    hands;
    resizing;
    watching;
    listening = new AbortController();
    flow = null;
    open = /* @__PURE__ */ new Map();
    files = "";
    title = "";
    language = null;
    wording = ENGLISH;
    cover = null;
    marks = [];
    finds = [];
    chosen = null;
    selection = null;
    isSettled = true;
    wasAsked = false;
    held = null;
    /** Whether the app has a way back from an enlarged part. */
    enlarges = false;
    enlarging;
    /** The word on which the word cursor is put when the section is there that the keys have led to. */
    awaited = null;
    /** A note in another section, whose sheet is on its way. */
    note = null;
    constructor(element2, tell2) {
      this.element = element2;
      this.tell = tell2;
      this.size = { width: element2.clientWidth, height: element2.clientHeight };
      if (getComputedStyle(element2).position === "static") element2.style.position = "relative";
      element2.style.overflow = "hidden";
      element2.style.userSelect = "none";
      element2.style.setProperty("-webkit-user-select", "none");
      if (!element2.hasAttribute("tabindex")) element2.tabIndex = 0;
      if (!element2.hasAttribute("role")) element2.setAttribute("role", "group");
      Object.assign(this.stage.style, { position: "absolute", inset: "0", isolation: "isolate" });
      Object.assign(this.layer.style, { position: "absolute", inset: "0", zIndex: "1" });
      this.layer.dataset.layer = "";
      this.handles = { start: this.makeHandle("start"), end: this.makeHandle("end") };
      element2.append(this.stage, this.layer, this.handles.start, this.handles.end);
      this.enlarging = new Enlarging(this, (part) => {
        this.layer.style.touchAction = part || this.look.flow === "pages" ? "none" : "pan-y";
        if (part) this.select(null);
        this.tell({ type: "enlarged", part });
      });
      this.hands = new Hands(element2, this.handTasks());
      const { signal } = this.listening;
      element2.addEventListener("keydown", (event) => this.onKey(event), { signal });
      this.stage.addEventListener("scroll", () => this.placeHandles(), { signal, capture: true, passive: true });
      this.resizing = new ResizeObserver(() => this.resize());
      this.resizing.observe(element2);
      this.watching = setInterval(() => this.watch(), WATCH_MS);
      this.tell({ type: "ready" });
    }
    // Commands
    send(command) {
      switch (command.type) {
        case "open":
          return this.openBook(command);
        case "files":
          this.files = command.files;
          return;
        case "cover":
          return this.setCover(command.address);
        case "look":
          return this.setLook(command.look);
        case "marks":
          this.marks = command.marks;
          return this.drawAll();
        case "finds":
          this.finds = command.finds;
          return this.drawAll();
        case "choose":
          this.chosen = command.mark;
          return this.drawAll();
        case "go":
          return this.go(command.to, "jump");
        case "turn":
          return this.turn(command.by);
        case "key":
          this.press(command.key, command.shift);
          return;
        case "select":
          return this.selectPassage(command.passage);
        case "retry":
          return this.retry();
        case "focus":
          return this.element.focus({ preventScroll: true });
      }
    }
    openBook(command) {
      this.closeBook();
      this.book = new Book(command.sections, command.chapters, command.rightToLeft);
      this.files = command.files;
      this.title = command.title;
      this.language = command.language;
      this.look = command.look;
      this.marks = command.marks;
      this.enlarges = command.enlarges ?? false;
      this.wording = { ...ENGLISH, ...command.wording };
      this.element.setAttribute("aria-label", command.title);
      this.startFlow();
      const goal = this.goalFor(command.at);
      if (goal && this.book.section(goal.section)) this.flow?.go(goal, "open");
      else this.go("start", "open");
    }
    startFlow() {
      this.flow = this.look.flow === "scroll" ? new ScrollFlow(this) : new PagesFlow(this);
      this.layer.style.touchAction = this.look.flow === "scroll" ? "pan-y" : "none";
      if (this.look.flow === "scroll") this.stage.querySelector("[data-scroller] > div")?.append(this.layer);
      else this.stage.after(this.layer);
    }
    closeBook() {
      this.enlarging.end(true);
      this.stage.after(this.layer);
      this.flow?.dispose();
      this.flow = null;
      this.selection = null;
      this.finds = [];
      this.chosen = null;
      this.note = null;
      this.awaited = null;
      this.said = { sight: "", states: /* @__PURE__ */ new Map() };
      this.saidOfPictures = "";
      this.cover = null;
      for (const sheet of this.open.values()) sheet.dispose();
      this.open.clear();
      this.placeHandles();
    }
    setLook(look) {
      const former = this.look;
      this.enlarging.end(true);
      this.look = look;
      if (!this.flow) return;
      if (former.flow === look.flow) return this.flow.relay();
      const { pending, anchor } = this.flow;
      this.stage.after(this.layer);
      this.flow.dispose();
      for (const sheet of this.open.values()) sheet.dispose();
      this.open.clear();
      this.startFlow();
      if (pending) this.flow.go(pending.goal, pending.by);
      else if (anchor) this.flow.go(anchor, "layout");
    }
    turn(step) {
      this.enlarging.end(true);
      this.flow?.turn(step);
    }
    go(to, by) {
      this.enlarging.end(true);
      const goal = this.goalFor(to);
      if (goal) this.flow?.go(goal, by);
    }
    goalFor(to) {
      const linear = this.book.sections.filter((section) => section.linear);
      if (to === "start") return linear.length > 0 ? { section: linear[0].number, character: 0 } : null;
      if (to === "end") return linear.length > 0 ? { section: linear[linear.length - 1].number, end: true } : null;
      if ("share" in to) return this.book.sections.length > 0 ? this.book.placeAt(to.share) : null;
      if ("character" in to) return to;
      return to.element === null ? { section: to.section, character: 0 } : { section: to.section, element: to.element };
    }
    retry() {
      const sheets = this.flow?.sheets ?? [];
      for (const sheet of sheets) sheet.retryPictures();
      const failed = sheets.filter(({ state }) => state === "failed");
      for (const sheet of failed) {
        sheet.dispose();
        this.open.delete(sheet.section.number);
      }
      if (failed.length > 0) this.flow?.relay();
    }
    resize() {
      const size = { width: this.element.clientWidth, height: this.element.clientHeight };
      if (size.width === 0 || size.height === 0) return;
      if (size.width === this.size.width && size.height === this.size.height) return;
      this.size = size;
      this.enlarging.end(true);
      this.flow?.relay();
    }
    // What the pages need
    get hasRoom() {
      return this.size.width > 0 && this.size.height > 0;
    }
    get isStill() {
      return this.look.still ?? matchMedia("(prefers-reduced-motion: reduce)").matches;
    }
    sheet(section) {
      const known = this.open.get(section.number);
      if (known) return known;
      const title = this.book.titleOf(section, this.title);
      const { language, wording, book: { rightToLeft } } = this;
      const sheet = new Sheet(section, this.files, title, { language, rightToLeft, wording }, {
        onChange: (changed) => this.onSheet(changed),
        onPress: (pressed, link) => this.follow(pressed, link, "keys"),
        onRetry: (failed, picture) => this.retryPicture(failed, picture)
      });
      if (this.isCover(section)) sheet.setCover(this.cover);
      this.open.set(section.number, sheet);
      return sheet;
    }
    /** Whether the book begins with a section that is one picture. */
    isCover(section) {
      return section.length === 1 && section === this.book.sections.find(({ linear }) => linear);
    }
    setCover(address) {
      this.cover = address;
      for (const sheet of this.open.values()) if (this.isCover(sheet.section)) sheet.setCover(address);
    }
    /** The button goes with its notice, and hands the focus to the pages when it has it. */
    retryPicture(sheet, picture) {
      const hadFocus = sheet.element.contains(document.activeElement);
      sheet.retryPictures(picture);
      if (hadFocus) this.element.focus({ preventScroll: true });
    }
    opened(section) {
      return this.open.get(section) ?? null;
    }
    keep(sections) {
      for (const [number, sheet] of this.open) {
        if (sections.has(number) || sheet === this.note?.sheet) continue;
        sheet.dispose();
        this.open.delete(number);
      }
    }
    onSheet(sheet) {
      if (this.open.get(sheet.section.number) !== sheet) return;
      if (sheet === this.note?.sheet) this.showNote();
      this.flow?.onSheet(sheet);
    }
    onLaid(sheet) {
      this.draw(sheet);
    }
    onState({ section, state }) {
      const now = state === "ready" ? "shown" : state;
      const sight = this.flow?.sheets.map((sheet) => sheet.section.number).join() ?? "";
      if (sight !== this.said.sight) this.said = { sight, states: /* @__PURE__ */ new Map() };
      if (this.said.states.get(section.number) === now) return;
      this.said.states.set(section.number, now);
      this.tell({ type: "section", section: section.number, state: now });
    }
    /** What was said of the sections in sight, since each layout says it again. */
    said = { sight: "", states: /* @__PURE__ */ new Map() };
    saidOfPictures = "";
    /**
     * Says how many pictures in sight have a notice in their place, also when another try has ended as the one before it.
     * While a part is enlarged, no others count.
     */
    sayPictures() {
      if (this.enlarging.part) return;
      const window2 = this.element.getBoundingClientRect();
      const seen = (this.flow?.sheets ?? []).flatMap(({ section: { number }, notices }) => notices.inSight(window2).map((outcome) => ({ ...outcome, section: number })));
      const now = seen.length === 0 ? "" : JSON.stringify(seen);
      if (now === this.saidOfPictures) return;
      this.saidOfPictures = now;
      const count = (sought) => seen.filter(({ state }) => state === sought).length;
      this.tell({ type: "pictures", loading: count("loading"), failed: count("failed") });
    }
    onEdge(side) {
      this.tell({ type: "edge", side });
    }
    onSight(by) {
      const sight = this.flow?.sight;
      if (!sight) return;
      this.leaveSelection(sight);
      const held = this.flow?.anchor ?? sight.start;
      this.tell({
        type: "place",
        by,
        start: sight.start,
        end: sight.end,
        held,
        share: { start: this.book.shareOf(sight.start), end: this.book.shareOf(sight.end) },
        chapter: this.book.chapterAt(held),
        pages: sight.pages,
        around: this.around(sight.start.section, sight.start.character, sight.start.character)
      });
      this.takeAwaited();
    }
    around(section, start, end) {
      const text = this.open.get(section)?.content?.text;
      return {
        before: text?.slice(start - SURROUNDINGS, start) ?? "",
        after: text?.slice(end, end + SURROUNDINGS) ?? ""
      };
    }
    // Marks
    drawAll() {
      for (const sheet of this.open.values()) this.draw(sheet);
    }
    draw(sheet) {
      const here = ({ section }) => section === sheet.section.number;
      sheet.draw({ highlights: this.marks.filter(here), chosen: this.chosen, finds: this.finds.filter(here) }, this.look);
      this.drawSelection(sheet);
    }
    drawSelection(sheet) {
      const selection = this.selection?.section === sheet.section.number ? this.selection : null;
      sheet.drawSelection({
        range: selection && rangeOf(selection),
        cursor: selection?.hand === "keys" ? selection.head : null
      }, this.look);
    }
    // From points to words
    originOf(sheet) {
      const [own, host] = [sheet.element.getBoundingClientRect(), this.element.getBoundingClientRect()];
      return { x: own.left - host.left, y: own.top - host.top };
    }
    onSheetAt(sheet, { x, y }) {
      const origin = this.originOf(sheet);
      return { x: x - origin.x, y: y - origin.y };
    }
    /** The sheet under a point. */
    sheetAt(point) {
      return this.flow?.sheets.find((sheet) => {
        const { x, y } = this.onSheetAt(sheet, point);
        return x >= 0 && y >= 0 && x < sheet.size.width && y < sheet.size.height;
      }) ?? null;
    }
    wordUnder(point, reach) {
      const sheet = this.sheetAt(point);
      const word = sheet?.content?.wordAt(this.onSheetAt(sheet, point), reach);
      return sheet && word ? { sheet, word } : null;
    }
    wordNearest(section, point) {
      const sheet = this.open.get(section);
      if (!sheet?.content || !this.flow) return null;
      const at2 = this.onSheetAt(sheet, point);
      const [area] = [...this.flow.areasOf(sheet)].sort((one, other) => distanceTo(one, at2).x - distanceTo(other, at2).x);
      return area ? sheet.content.wordNear(at2, area) : null;
    }
    /** The lines of a passage that are in sight, on the engine's element. */
    linesInSight(sheet, start, end) {
      const { content } = sheet;
      if (!content) return [];
      const seen = { left: 0, top: 0, ...this.size };
      return content.linesOf(start, end).map((line) => moved(content.onSheet(line), this.originOf(sheet))).filter((line) => overlaps(line, seen));
    }
    boxOf(sheet, start, end) {
      const lines = this.linesInSight(sheet, start, end);
      return lines.length > 0 ? around(lines) : { left: this.size.width / 2, top: this.size.height / 2, width: 0, height: 0 };
    }
    // Selecting
    select(selection, isSettled = true, isAsked = false) {
      const former = this.selection;
      this.selection = selection;
      this.isSettled = isSettled;
      this.wasAsked = isAsked;
      for (const section of /* @__PURE__ */ new Set([former?.section, selection?.section])) {
        const sheet = section === void 0 ? null : this.open.get(section);
        if (sheet) this.drawSelection(sheet);
      }
      this.placeHandles();
      const hadRange = former !== null && rangeOf(former) !== null;
      if (hadRange || selection && rangeOf(selection)) this.saySelection();
    }
    saySelection() {
      const { selection } = this;
      const range = selection && rangeOf(selection);
      const sheet = selection && this.open.get(selection.section);
      const text = sheet?.content?.text;
      if (!range || !text) return this.tell({ type: "selection", selected: null });
      this.tell({
        type: "selection",
        selected: {
          section: selection.section,
          ...range,
          text: text.passage(range.start, range.end),
          around: this.around(selection.section, range.start, range.end),
          box: this.boxOf(sheet, range.start, range.end),
          hand: selection.hand,
          settled: this.isSettled,
          asked: this.wasAsked
        }
      });
    }
    selectPassage(passage) {
      const words = passage && this.open.get(passage.section)?.content?.words;
      const first = passage && words?.from(passage.start);
      const last = passage && words?.upTo(passage.end - 1);
      this.select(passage && first && last && first.start <= last.start ? { section: passage.section, anchor: first, head: last, hand: "mouse" } : null);
    }
    /** A selection ends when the word that it reaches to is out of sight, and otherwise its bar moves with it. */
    leaveSelection(sight) {
      const { selection } = this;
      if (!selection) return;
      const { section, head } = selection;
      const isBefore = section < sight.start.section || section === sight.start.section && head.end <= sight.start.character;
      const isBehind2 = section > sight.end.section || section === sight.end.section && head.start >= sight.end.character;
      if (isBefore || isBehind2) return this.select(null);
      this.placeHandles();
      if (rangeOf(selection)) this.saySelection();
    }
    // Handles
    makeHandle(name) {
      const handle = document.createElement("div");
      Object.assign(handle.style, {
        position: "absolute",
        left: "0",
        top: "0",
        width: `${KNOB}px`,
        height: `${KNOB}px`,
        margin: `${-KNOB / 2}px 0 0 ${-KNOB / 2}px`,
        boxSizing: "content-box",
        borderRadius: "9999px",
        pointerEvents: "none",
        display: "none"
      });
      handle.dataset.handle = name;
      handle.setAttribute("aria-hidden", "true");
      return handle;
    }
    /** The first and last line of what a finger has selected, whose ends it can take. */
    get grips() {
      const { selection } = this;
      const range = selection?.hand === "finger" ? rangeOf(selection) : null;
      const sheet = selection && this.open.get(selection.section);
      const lines = range && sheet ? this.linesInSight(sheet, range.start, range.end) : [];
      const first = lines[0];
      const last = lines.at(-1);
      if (!first || !last) return null;
      const isVertical = sheet?.content?.isVertical ?? false;
      const readsLeft = sheet?.content?.readsLeft ?? false;
      const grip = (line, isStart) => {
        const { x, y } = middleOf(line);
        if (isVertical) {
          const end2 = isStart ? line.top : line.top + line.height;
          return { line, knob: { x, y: end2 + (isStart ? -KNOB / 2 : KNOB / 2) }, middle: { x, y: end2 } };
        }
        const end = isStart === readsLeft ? line.left + line.width : line.left;
        return { line, knob: { x: end, y: line.top + line.height + KNOB / 2 }, middle: { x: end, y } };
      };
      return { start: grip(first, true), end: grip(last, false) };
    }
    placeHandles() {
      const { grips } = this;
      const { cursor, edge } = inksOf(this.look);
      for (const name of ["start", "end"]) {
        const { style } = this.handles[name];
        style.display = grips ? "block" : "none";
        if (!grips) continue;
        style.transform = `translate(${grips[name].knob.x}px, ${grips[name].knob.y}px)`;
        style.border = `2px solid ${edge}`;
        style.background = cursor;
      }
    }
    // Hands
    handTasks() {
      const view2 = () => this;
      return {
        get swipes() {
          return view2().look.flow === "pages";
        },
        get width() {
          return view2().size.width;
        },
        get rightToLeft() {
          return view2().book.rightToLeft;
        },
        press: (at2, hand) => this.onPress(at2, hand),
        hover: (at2) => {
          this.layer.style.cursor = this.cursorAt(at2);
        },
        doublePress: (at2, hand) => this.onDoublePress(at2, hand),
        get isEnlarged() {
          return view2().enlarging.part !== null;
        },
        pan: (by) => this.enlarging.move(by),
        beginPinch: (at2) => this.beginPinch(at2),
        pinch: (factor, from, to) => this.enlarging.pinch(this.pinched, factor, from, to),
        endPinch: () => this.enlarging.endPinch(),
        beginSelection: (at2, hand) => this.beginSelection(at2, hand),
        extendSelection: (to) => this.extendSelection(to),
        endSelection: () => this.endSelection(),
        takeHandle: (at2) => this.takeHandle(at2),
        moveHandle: (to) => this.moveHandle(to),
        drag: (by) => this.flow?.drag(by),
        release: (turns) => this.flow?.release(turns),
        turn: (step) => this.turn(step)
      };
    }
    cursorAt(at2) {
      if (this.enlarging.part) return "grab";
      const sheet = this.sheetAt(at2);
      if (!sheet?.content) return "";
      if (this.retryAt(at2) || sheet.content.linkAt(this.onSheetAt(sheet, at2)) || this.markAt(at2)) return "pointer";
      return this.enlargeableAt(at2) ? "zoom-in" : this.wordUnder(at2, 0) ? "text" : "";
    }
    beginSelection(at2, hand) {
      const found = this.wordUnder(at2, hand === "finger" ? FINGER_REACH : 0);
      if (!found) return false;
      this.select({ section: found.sheet.section.number, anchor: found.word, head: found.word, hand }, false);
      return true;
    }
    extendSelection(to) {
      const { selection } = this;
      const word = selection && this.wordNearest(selection.section, to);
      if (selection && word && word.start !== selection.head.start) this.select({ ...selection, head: word }, false);
    }
    endSelection() {
      this.held = null;
      if (this.selection) this.select(this.selection);
    }
    takeHandle(at2) {
      const { grips } = this;
      if (!grips) return null;
      const away = (name2) => Math.hypot(at2.x - grips[name2].knob.x, at2.y - grips[name2].knob.y);
      const name = away("end") <= away("start") ? "end" : "start";
      if (away(name) > HANDLE_REACH) return null;
      this.held = name;
      return grips[name].middle;
    }
    /** An end that passes the other one becomes that end. */
    moveHandle(to) {
      const { selection, held } = this;
      const words = selection && this.open.get(selection.section)?.content?.words;
      const range = selection && rangeOf(selection);
      const word = selection && this.wordNearest(selection.section, to);
      if (!words || !range || !held || !word || word.start === selection.head.start) return;
      const fixed = this.anchorFor(selection, held);
      this.select({ ...selection, anchor: fixed, head: word }, false);
      this.held = word.start < fixed.start ? "start" : "end";
    }
    /** The word at the end that is not held. */
    anchorFor({ anchor, head }, held) {
      const other = anchor ?? head;
      const [first, last] = other.start <= head.start ? [other, head] : [head, other];
      return held === "start" ? last : first;
    }
    markAt(at2) {
      const sheet = this.sheetAt(at2);
      if (!sheet?.content) return null;
      const { content } = sheet;
      const point = this.onSheetAt(sheet, at2);
      const character = content.characterAt(point);
      if (character === null) return null;
      const [mark] = this.marks.filter(({ section, start, end }) => section === sheet.section.number && start <= character && character <= end).filter(({ start, end }) => content.linesOf(start, end).some((line) => {
        const { x, y } = distanceTo(content.onSheet(line), point);
        return x === 0 && y === 0;
      })).sort((one, other) => one.end - one.start - (other.end - other.start));
      return mark ?? null;
    }
    /** The button at a point that loads a picture again. */
    retryAt({ x, y }) {
      const { left, top } = this.element.getBoundingClientRect();
      return this.sheetAt({ x, y })?.notices.buttonAt({ x: left + x, y: top + y }) ?? null;
    }
    onPress(at2, hand) {
      if (this.enlarging.part) return this.enlarging.end();
      const button = this.retryAt(at2);
      if (button) return button.click();
      const sheet = this.sheetAt(at2);
      const link = sheet?.content?.linkAt(this.onSheetAt(sheet, at2), hand === "finger" ? FINGER_REACH : 0);
      if (sheet && link) return this.follow(sheet, link, hand);
      const mark = this.markAt(at2);
      if (sheet && mark) {
        this.select(null);
        return this.tell({ type: "mark", mark: mark.id, box: this.boxOf(sheet, mark.start, mark.end), hand });
      }
      if (this.selection) {
        const hadRange = rangeOf(this.selection) !== null;
        this.select(null);
        if (hadRange) return;
      }
      const found = this.isEdgeTap(at2, hand) ? null : this.enlargeableAt(at2);
      if (found) return this.enlarging.show(found.part, found.box, found.zoom);
      this.tell({ type: "tap", zone: this.zoneOf(at2), hand });
    }
    zoneOf(at2) {
      const edge = edgeWidth(this.size.width, pageRoom(this.look, this.size, this.sheetAt(at2)?.content?.kind ?? "text").shown);
      if (at2.x < edge) return "left";
      return at2.x > this.size.width - edge ? "right" : "middle";
    }
    /** A tap that turns the pages, which goes before whatever lies below it. */
    isEdgeTap(at2, hand) {
      return hand === "finger" && this.look.flow === "pages" && this.zoneOf(at2) !== "middle";
    }
    /** Enlarges what fills the view already, or selects the word for a mouse. A link or a highlight takes each click for itself. */
    onDoublePress(at2, hand) {
      if (!this.enlarging.part && this.isEdgeTap(at2, hand)) return this.onPress(at2, hand);
      const sheet = this.sheetAt(at2);
      const isTaken = this.retryAt(at2) || sheet?.content?.linkAt(this.onSheetAt(sheet, at2)) || this.markAt(at2);
      const filling = isTaken || this.enlarging.part ? null : this.partOfWhole(sheet) ?? this.partOfTextAt(at2)?.part;
      if (filling) return this.enlarging.show(filling, { left: at2.x, top: at2.y, width: 0, height: 0 }, DOUBLE_PRESS_ZOOM);
      if (isTaken || this.enlarging.part || hand === "finger" || !this.beginSelection(at2, "mouse")) return this.onPress(at2, hand);
      this.endSelection();
    }
    // Enlarging
    /** What a sheet is that shows one thing as a whole, whose single press belongs to the app. */
    partOfWhole(sheet) {
      if (!this.enlarges || sheet?.state !== "ready") return null;
      if (sheet.section.fixedSize) return "page";
      return sheet.content?.hasPlate ? "picture" : null;
    }
    /** A picture within the text or a table that was made narrower, and how much larger the whole of it can be seen. */
    partOfTextAt(at2) {
      const sheet = this.enlarges ? this.sheetAt(at2) : null;
      if (!sheet || this.partOfWhole(sheet)) return null;
      const found = sheet.content?.partAt(this.onSheetAt(sheet, at2));
      if (!found) return null;
      const box = moved(found.box, this.originOf(sheet));
      if (found.part === "table") {
        const zoom = Math.min(LARGEST, 1 / found.shrunk);
        return zoom < WORTH_ENLARGING ? null : { part: "table", box, zoom };
      }
      if (box.height < LINES_OF_A_SIGN * this.look.size) return null;
      return { part: "picture", box, zoom: Math.min(LARGEST, this.size.width / box.width, this.size.height / box.height) };
    }
    /** What a press enlarges. A picture that fills the view already leaves a single press to the app. */
    enlargeableAt(at2) {
      const found = this.partOfTextAt(at2);
      return found && found.zoom >= WORTH_ENLARGING ? found : null;
    }
    /** What two fingers take hold of. */
    pinched = "page";
    beginPinch(at2) {
      const sheet = this.sheetAt(at2);
      const part = this.enlarging.part ?? this.partOfWhole(sheet) ?? this.partOfTextAt(at2)?.part ?? null;
      if (part === null) return false;
      this.pinched = part;
      this.enlarging.beginPinch();
      return true;
    }
    // Links
    follow(sheet, link, hand) {
      const { content, section: { number: section } } = sheet;
      if (!content) return;
      const boxes = content.boxesOfLink(link).map((box) => moved(box, this.originOf(sheet)));
      const pressed = {
        from: { section, character: content.text.placeOf(link.element) },
        label: link.element.textContent?.trim() ?? "",
        box: boxes.length > 0 ? around(boxes) : this.boxOf(sheet, 0, 0),
        hand
      };
      const { to } = link;
      const isNote = link.isNote || looksLikeNote(link, content);
      const target = isNote && "section" in to && to.element !== null ? this.book.section(to.section) : null;
      if (!target) return this.tell({ type: "link", to, ...pressed });
      this.note = { ...pressed, link, sheet: this.sheet(target) };
      if (this.note.sheet.state === "loading") this.flow?.load(this.note.sheet);
      else this.showNote();
    }
    /** Says what the pressed note holds. One that is not there is a link like any other. */
    showNote() {
      if (!this.note) return;
      const { link, sheet: { content, section: { number: section } }, from, label, box, hand } = this.note;
      const { to } = link;
      this.note = null;
      if (!("section" in to)) return;
      const element2 = to.element === null ? null : content?.elementNamed(to.element);
      const pressed = this.open.get(from.section)?.content;
      const back = element2 && content && pressed ? wayBack(link, pressed, element2, content) : null;
      const paragraphs = element2 && content && (link.isNote || back) ? noteAt(element2, content.text, back) : [];
      this.tell(element2 && content && paragraphs.length > 0 ? { type: "note", from, to: { section, character: content.text.placeOf(element2) }, content: paragraphs, label: noteNumber(label), box, hand } : { type: "link", from, to, label, box, hand });
    }
    /** Finds what a screen reader did in a frame: a link that it followed, or a page that it scrolled to. */
    watch() {
      for (const sheet of this.flow?.sheets ?? []) {
        const link = sheet.content?.takeFollowed();
        if (link) this.follow(sheet, link, "keys");
      }
      this.flow?.mend();
      this.sayPictures();
    }
    // Keys
    onKey(event) {
      const { key, shiftKey: shift, ctrlKey: control, altKey: alt, metaKey: meta } = event;
      if (event.defaultPrevented || MODIFIERS.includes(key)) return;
      if ((key === "Enter" || key === " ") && event.target instanceof HTMLButtonElement) return;
      if (!control && !alt && !meta && this.press(key, shift)) return event.preventDefault();
      this.tell({ type: "key", key, shift, control, alt, meta });
    }
    /** Takes a key, or says that the pages have no use for it. */
    press(key, isShifted) {
      if (!this.flow) return false;
      if (key === "Escape" && this.enlarging.part) {
        this.enlarging.end();
        return true;
      }
      if (this.pressForWords(key, isShifted)) return true;
      if (isShifted) return false;
      const { rightToLeft } = this.book;
      switch (key) {
        case "ArrowRight":
          this.turn(rightToLeft ? -1 : 1);
          return true;
        case "ArrowLeft":
          this.turn(rightToLeft ? 1 : -1);
          return true;
        case "ArrowDown":
          return this.nudge(1);
        case "ArrowUp":
          return this.nudge(-1);
        case "PageDown":
        case " ":
          this.turn(1);
          return true;
        case "PageUp":
          this.turn(-1);
          return true;
        case "Home":
          this.go("start", "jump");
          return true;
        case "End":
          this.go("end", "jump");
          return true;
        default:
          return false;
      }
    }
    nudge(step) {
      this.enlarging.end(true);
      return this.flow.nudge(step);
    }
    pressForWords(key, isShifted) {
      const { selection } = this;
      if (key === "Enter" && !isShifted) {
        if (selection) this.ask(selection);
        else if (!this.putCursor()) this.flow?.sheets.forEach((sheet2) => sheet2.retryPictures());
        return true;
      }
      if (!selection) return false;
      if (key === "Escape") {
        const isCursorLeft = selection.anchor !== null && selection.hand === "keys";
        this.select(isCursorLeft ? { ...selection, anchor: null } : null);
        return true;
      }
      const sheet = this.open.get(selection.section);
      const move = sheet?.content ? moveOf(key, sheet.content) : null;
      if (!sheet?.content || !move) return false;
      const word = wordAfter(move, selection.head, sheet.content);
      if (word) this.lead({ ...selection, anchor: isShifted ? selection.anchor ?? selection.head : null, head: word, hand: "keys" });
      else if (!isShifted) this.leaveSection(goesOn(move));
      return true;
    }
    /** Goes on with the cursor in the section before or after, which may be in sight already. */
    leaveSection(isForward) {
      const next = this.selection && this.book.beside(this.selection.section, isForward ? 1 : -1);
      if (!next) return;
      const awaited = { section: next.number, word: isForward ? "first" : "last" };
      if (this.putCursorIn(awaited)) return;
      this.select(null);
      this.awaited = awaited;
      this.flow?.go(isForward ? { section: next.number, character: 0 } : { section: next.number, end: true }, "turn");
    }
    /** Puts the word cursor on the first word in sight, if there is one. */
    putCursor() {
      const sight = this.flow?.sight;
      if (!sight) return false;
      for (const { section: { number: section }, content } of this.flow?.sheets ?? []) {
        const head = content?.words.from(section === sight.start.section ? sight.start.character : 0);
        const isInSight = head && (section < sight.end.section || section === sight.end.section && head.start < sight.end.character);
        if (!head || !isInSight) continue;
        this.lead({ section, anchor: null, head, hand: "keys" });
        return true;
      }
      return false;
    }
    /** Puts the word cursor into a section, if that is there and has words. */
    putCursorIn({ section, word }) {
      const sheet = this.open.get(section);
      const { words, text } = sheet?.state === "ready" ? sheet.content ?? {} : {};
      const head = word === "first" ? words?.from(0) : words?.upTo((text?.length ?? 0) - 1);
      if (head) this.lead({ section, anchor: null, head, hand: "keys" });
      return Boolean(head);
    }
    takeAwaited() {
      const { awaited } = this;
      this.awaited = null;
      if (awaited) this.putCursorIn(awaited);
    }
    /** Leads the word cursor to a word and brings it into sight. */
    lead(selection) {
      const sheet = this.open.get(selection.section);
      const text = sheet?.content?.text;
      if (!sheet || !text) return;
      this.select(selection);
      this.flow?.show(sheet, selection.head.start);
      const range = rangeOf(selection);
      this.tell({
        type: "cursor",
        word: text.slice(selection.head.start, selection.head.end),
        selected: range ? this.countWords(sheet, range) : 0
      });
    }
    countWords(sheet, { start, end }) {
      const words = sheet.content?.words;
      let count = 0;
      for (let word = words?.at(start) ?? null; word && word.start < end; word = words?.next(word) ?? null) count++;
      return count;
    }
    /** Enter on the word cursor presses the link or highlight there, or selects the word and asks for the bar. */
    ask(selection) {
      const sheet = this.open.get(selection.section);
      const { content } = sheet ?? {};
      if (!sheet || !content) return;
      if (rangeOf(selection)) return this.select(selection, true, true);
      const { start, end } = selection.head;
      const link = content.links.over(content.text, start, end);
      if (link) return this.follow(sheet, link, "keys");
      const [mark] = this.marks.filter((other) => other.section === selection.section && other.start < end && other.end > start).sort((one, other) => one.end - one.start - (other.end - other.start));
      if (mark) {
        return this.tell({ type: "mark", mark: mark.id, box: this.boxOf(sheet, mark.start, mark.end), hand: "keys" });
      }
      this.select({ ...selection, anchor: selection.head }, true, true);
    }
    close() {
      this.closeBook();
      clearInterval(this.watching);
      this.resizing.disconnect();
      this.listening.abort();
      this.hands.dispose();
      this.stage.remove();
      this.layer.remove();
      this.handles.start.remove();
      this.handles.end.remove();
    }
  };

  // host/host.ts
  var waiting = [];
  var bridge = null;
  function tell(event) {
    const message = JSON.stringify(event);
    if (bridge) bridge.postMessage(message);
    else waiting.push(message);
  }
  var element = document.createElement("main");
  Object.assign(document.documentElement.style, { height: "100%" });
  Object.assign(document.body.style, { height: "100%", margin: "0", overflow: "hidden", background: "transparent" });
  Object.assign(element.style, { height: "100%", outline: "none" });
  document.body.prepend(element);
  var view = new BookView(element, tell);
  window.baanderBook = {
    send: (command) => view.send(typeof command === "string" ? JSON.parse(command) : command),
    connect: (next) => {
      bridge = next;
      bridge.onmessage = ({ data }) => window.baanderBook.send(data);
      waiting.splice(0).forEach((message) => next.postMessage(message));
    }
  };
  if (window.baanderBookBridge) window.baanderBook.connect(window.baanderBookBridge);
})();
