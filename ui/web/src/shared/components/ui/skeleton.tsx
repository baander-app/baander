import styled, { type DataAttributes } from 'styled-components';

export const Skeleton = styled.div.attrs<DataAttributes>({ 'data-slot': 'skeleton' })`
  display: inline-block;
  width: 100%;
  background-color: var(--color-muted);
  border-radius: ${({ theme }) => theme.radii.md};
  animation: pulse 2s cubic-bezier(0.4, 0, 0.6, 1) infinite;

  @keyframes pulse {
    0%, 100% { opacity: 1; }
    50% { opacity: 0.5; }
  }
`;
