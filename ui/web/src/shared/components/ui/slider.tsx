import * as React from 'react';
import styled from 'styled-components';
import { Slider as SliderPrimitive } from 'radix-ui';
import { focusVisibleRing } from '@/shared/theme';

const StyledRoot = styled(SliderPrimitive.Root)`
  position: relative;
  display: flex;
  width: 100%;
  touch-action: none;
  user-select: none;
  align-items: center;
  &[data-disabled] { opacity: 0.5; }
  &[data-orientation="vertical"] { height: 100%; min-height: 10rem; width: auto; flex-direction: column; }

  /* A finger finds the line and its thumb over 44 px. */
  @media (pointer: coarse) {
    &::before { content: ''; position: absolute; }
    &[data-orientation="horizontal"]::before { inset-inline: 0; inset-block: calc(50% - 1.375rem); }
    &[data-orientation="vertical"]::before { inset-block: 0; inset-inline: calc(50% - 1.375rem); }
  }
`;

/* No two colors of a mood differ enough from each other and from the surface, so the thickness tells what is filled. */
const StyledTrack = styled(SliderPrimitive.Track)`
  position: relative;
  flex-grow: 1;
  border-radius: 9999px;
  background-color: var(--color-input-boundary);
  &[data-orientation="horizontal"] { height: 2px; width: 100%; }
  &[data-orientation="vertical"] { height: 100%; width: 2px; }
`;

const StyledRange = styled(SliderPrimitive.Range)`
  position: absolute;
  border-radius: 9999px;
  background-color: var(--color-accent-text);
  user-select: none;
  &[data-orientation="horizontal"] { inset-block: -1px; }
  &[data-orientation="vertical"] { inset-inline: -1px; }
`;

const StyledThumb = styled(SliderPrimitive.Thumb)`
  position: relative;
  display: block;
  width: 0.75rem;
  height: 0.75rem;
  flex-shrink: 0;
  border-radius: 9999px;
  border: 1px solid var(--color-ring);
  background-color: var(--color-foreground);
  ${focusVisibleRing}
  transition: color var(--duration-hover) ease-out, box-shadow var(--duration-hover) ease-out;
  user-select: none;
  &::after { content: ''; position: absolute; inset: -0.5rem; }
  &:hover { box-shadow: 0 0 0 3px color-mix(in srgb, var(--color-ring) 50%, transparent); }
  &:active { box-shadow: 0 0 0 3px color-mix(in srgb, var(--color-ring) 50%, transparent); }
  &:disabled { pointer-events: none; opacity: 0.5; }
`;

function Slider({
  defaultValue,
  value,
  min = 0,
  max = 100,
  'aria-label': ariaLabel,
  'aria-labelledby': ariaLabelledBy,
  'aria-valuetext': ariaValueText,
  ...props
}: React.ComponentProps<typeof SliderPrimitive.Root>) {
  const _values = React.useMemo(
    () =>
      Array.isArray(value)
        ? value
        : Array.isArray(defaultValue)
          ? defaultValue
          : [min, max],
    [value, defaultValue, min, max]
  );

  return (
    <StyledRoot
      data-slot="slider"
      defaultValue={defaultValue}
      value={value}
      min={min}
      max={max}
      {...props}
    >
      <StyledTrack data-slot="slider-track">
        <StyledRange data-slot="slider-range" />
      </StyledTrack>
      {Array.from({ length: _values.length }, (_, index) => (
        <StyledThumb
          data-slot="slider-thumb"
          key={index}
          aria-label={ariaLabel}
          aria-labelledby={ariaLabelledBy}
          aria-valuetext={ariaValueText}
        />
      ))}
    </StyledRoot>
  );
}

export { Slider };
