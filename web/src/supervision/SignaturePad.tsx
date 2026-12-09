// A signature box: draw with a finger, pen or mouse, or type the name (the keyboard way to sign). Hands back a PNG
// data URL, or null while the box is empty. The server checks the PNG again; this is only the pen.
import { Eraser, PenLine, Type } from 'lucide-react';
import { useRef, useState, type PointerEvent } from 'react';

const WIDTH = 900;
const HEIGHT = 260;
const INK = '#1d1d1f';

type Props = {
  onChange: (png: string | null) => void;
  invalid?: boolean;
  /** The name the typed signature starts with (the signer's name from the form). */
  suggested?: string;
  /** id of the error text that says what is wrong with the signature. */
  errorId?: string;
};

export function SignaturePad({ onChange, invalid, suggested = '', errorId }: Props) {
  const canvas = useRef<HTMLCanvasElement>(null);
  const drawing = useRef<{ x: number; y: number } | null>(null);
  const [mode, setMode] = useState<'draw' | 'type'>('draw');
  const [typed, setTyped] = useState('');
  const [inked, setInked] = useState(false);

  const context = () => {
    const ctx = canvas.current?.getContext('2d') ?? null;
    if (ctx) {
      ctx.strokeStyle = INK;
      ctx.fillStyle = INK;
      ctx.lineWidth = 3.2;
      ctx.lineCap = 'round';
      ctx.lineJoin = 'round';
    }
    return ctx;
  };

  const clear = () => {
    context()?.clearRect(0, 0, WIDTH, HEIGHT);
    setInked(false);
    onChange(null);
  };

  // Typed signature: the name in a handwriting face, drawn into the same box.
  const type = (value: string) => {
    setTyped(value);
    const ctx = context();
    if (!ctx) return;
    ctx.clearRect(0, 0, WIDTH, HEIGHT);
    const name = value.trim();
    if (name === '') {
      setInked(false);
      onChange(null);
      return;
    }
    let size = 84;
    do {
      ctx.font = `italic ${size}px 'Segoe Script', 'Brush Script MT', 'Snell Roundhand', cursive`;
      size -= 4;
    } while (ctx.measureText(name).width > WIDTH - 80 && size > 24);
    ctx.textBaseline = 'middle';
    ctx.fillText(name, 40, HEIGHT / 2 + 6);
    setInked(true);
    onChange(canvas.current?.toDataURL('image/png') ?? null);
  };

  const point = (event: PointerEvent<HTMLCanvasElement>) => {
    const box = event.currentTarget.getBoundingClientRect();
    return { x: ((event.clientX - box.left) / box.width) * WIDTH, y: ((event.clientY - box.top) / box.height) * HEIGHT };
  };

  const down = (event: PointerEvent<HTMLCanvasElement>) => {
    if (mode !== 'draw') return;
    event.currentTarget.setPointerCapture(event.pointerId);
    const p = point(event);
    drawing.current = p;
    const ctx = context();
    ctx?.beginPath();
    ctx?.arc(p.x, p.y, 1.6, 0, Math.PI * 2);
    ctx?.fill();
  };
  const move = (event: PointerEvent<HTMLCanvasElement>) => {
    const from = drawing.current;
    if (!from) return;
    const to = point(event);
    const ctx = context();
    ctx?.beginPath();
    ctx?.moveTo(from.x, from.y);
    ctx?.lineTo(to.x, to.y);
    ctx?.stroke();
    drawing.current = to;
  };
  const up = () => {
    if (!drawing.current) return;
    drawing.current = null;
    setInked(true);
    onChange(canvas.current?.toDataURL('image/png') ?? null);
  };

  const switchTo = (next: 'draw' | 'type') => {
    if (next === mode) return;
    setMode(next);
    clear();
    // Typing starts from the name already on the form; the field takes focus (autoFocus) for keyboard signers.
    if (next === 'type') type(suggested);
    else setTyped('');
  };
  const described = invalid && errorId ? errorId : undefined;

  return (
    <div className="sig">
      <div className="sig-modes" role="group" aria-label="How to sign">
        <button type="button" id="sig-draw" className="btn btn-small" aria-pressed={mode === 'draw'} aria-describedby={described} onClick={() => switchTo('draw')}>
          <PenLine size={15} aria-hidden="true" /> Draw
        </button>
        <button type="button" className="btn btn-small" aria-pressed={mode === 'type'} onClick={() => switchTo('type')}>
          <Type size={15} aria-hidden="true" /> Type my name
        </button>
      </div>
      {mode === 'draw' && <p className="hint sig-hint">Sign on the line with your finger, a pen or the mouse.</p>}
      {mode === 'type' && (
        <div className="field">
          <label htmlFor="sig-typed">Your name, as your signature</label>
          {/* Rendered only after the signer picks "Type my name", so autoFocus follows their own action. */}
          <input id="sig-typed" className="input" value={typed} maxLength={80} autoComplete="name" autoFocus aria-invalid={invalid || undefined} aria-describedby={described} onChange={(e) => type(e.target.value)} />
        </div>
      )}
      <div className={`sig-box${inked ? ' sig-inked' : ''}${invalid ? ' sig-invalid' : ''}`}>
        <canvas
          ref={canvas}
          width={WIDTH}
          height={HEIGHT}
          role="img"
          aria-label={inked ? 'Your signature' : 'Empty signature box'}
          className={mode === 'draw' ? 'sig-pen' : undefined}
          onPointerDown={down}
          onPointerMove={move}
          onPointerUp={up}
          onPointerCancel={up}
        />
        <span className="sig-line" aria-hidden="true" />
      </div>
      <div className="row">
        <button type="button" className="btn btn-quiet btn-small" onClick={() => (mode === 'type' ? type('') : clear())} disabled={!inked}>
          <Eraser size={15} aria-hidden="true" /> Clear
        </button>
      </div>
    </div>
  );
}
