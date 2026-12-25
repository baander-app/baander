import { useState } from 'react'
import styled, { css } from 'styled-components'
import { type Genre } from '../../api/genre-admin-api'
import { ChevronRight, Pencil, Trash2 } from 'lucide-react'
import { interactiveTransition, focusVisibleRing, textRole } from '@/shared/theme'
import { ContentText } from '@/shared/typography'

interface GenreTreeNode extends Genre {
  children: GenreTreeNode[]
}

function buildGenreTree(genres: Genre[]): GenreTreeNode[] {
  const map = new Map<string, GenreTreeNode>()
  const roots: GenreTreeNode[] = []

  for (const g of genres) {
    map.set(g.publicId, { ...g, children: [] })
  }

  for (const node of map.values()) {
    if (node.parentId && map.has(node.parentId)) {
      map.get(node.parentId)!.children.push(node)
    } else {
      roots.push(node)
    }
  }

  return roots
}

const TreeContainer = styled.div`
  border-radius: var(--radius-lg, 0.5rem);
  border: 1px solid var(--color-border);
  background-color: var(--color-card);
  padding: 0.5rem;
`

const EmptyContainer = styled.div`
  border-radius: var(--radius-lg, 0.5rem);
  border: 1px solid var(--color-border);
  background-color: var(--color-card);
  padding: 2rem;
  text-align: center;
`

const EmptyText = styled.p`
  ${textRole('body-sm')}
  color: var(--color-muted-foreground);
`

const NodeRow = styled.div`
  display: flex;
  align-items: center;
  gap: 0.5rem;
  border-radius: 0.25rem;
  padding: 0.375rem 0.5rem;
  ${interactiveTransition(['background-color'])}

  &:hover { background-color: color-mix(in srgb, var(--color-highlight) 30%, transparent); }
`

const ExpandButton = styled.button<{ $hasChildren: boolean }>`
  ${focusVisibleRing}
  border: 0;
  background-color: transparent;
  color: var(--color-foreground);
  display: flex;
  height: 1.25rem;
  width: 1.25rem;
  flex-shrink: 0;
  align-items: center;
  justify-content: center;
  border-radius: var(--radius-md);

  ${({ $hasChildren }) => $hasChildren
    ? css`
        color: var(--color-muted-foreground);
        &:hover { color: var(--color-foreground); }
      `
    : css`
        color: transparent;
      `
  }
`

const ChevronIcon = styled(ChevronRight)<{ $expanded: boolean }>`
  transition: transform 80ms;

  ${({ $expanded }) => $expanded && css`transform: rotate(90deg);`}
`

const NodeName = styled(ContentText)`
  flex: 1;
`

const MbidLabel = styled.span`
  ${textRole('mono-sm')}
  color: var(--color-muted-foreground);
`

const Actions = styled.div`
  display: flex;
  gap: 0.25rem;
  opacity: 0;

  ${NodeRow}:hover &, ${NodeRow}:focus-within & { opacity: 1; }
  @media (hover: none) { opacity: 1; }
`

const ActionButton = styled.button`
  ${focusVisibleRing}
  border: 0;
  background-color: transparent;
  color: var(--color-foreground);
  border-radius: var(--radius-md);
  padding: 0.25rem;
  color: var(--color-muted-foreground);

  &:hover { color: var(--color-foreground); }
`

const DeleteActionButton = styled.button`
  ${focusVisibleRing}
  border: 0;
  background-color: transparent;
  color: var(--color-foreground);
  border-radius: var(--radius-md);
  padding: 0.25rem;
  color: var(--color-muted-foreground);

  &:hover { color: var(--color-destructive); }
`

function TreeNode({
  node,
  depth,
  onEdit,
  onDelete,
}: {
  node: GenreTreeNode
  depth: number
  onEdit: (genre: Genre) => void
  onDelete: (genre: Genre) => void
}) {
  const [expanded, setExpanded] = useState(depth < 1)
  const hasChildren = node.children.length > 0

  return (
    <div>
      <NodeRow style={{ paddingLeft: `${depth * 20 + 8}px` }}>
        <ExpandButton
          type="button"
          $hasChildren={hasChildren}
          onClick={() => hasChildren && setExpanded(!expanded)}
          disabled={!hasChildren}
          aria-label={`Genres under ${node.name}`}
          aria-expanded={hasChildren ? expanded : undefined}
        >
          <ChevronIcon size={12} strokeWidth={1.5} $expanded={expanded} />
        </ExpandButton>
        <NodeName textRole="body-sm" text={node.name} />
        {node.mbid && <MbidLabel>MBID</MbidLabel>}
        <Actions>
          <ActionButton type="button" onClick={() => onEdit(node)} aria-label={`Edit ${node.name}`}>
            <Pencil size={12} strokeWidth={1.5} />
          </ActionButton>
          <DeleteActionButton type="button" onClick={() => onDelete(node)} aria-label={`Delete ${node.name}`}>
            <Trash2 size={12} strokeWidth={1.5} />
          </DeleteActionButton>
        </Actions>
      </NodeRow>
      {expanded &&
        node.children.map((child) => (
          <TreeNode
            key={child.publicId}
            node={child}
            depth={depth + 1}
            onEdit={onEdit}
            onDelete={onDelete}
          />
        ))}
    </div>
  )
}

export function GenreTree({
  genres,
  onEdit,
  onDelete,
}: {
  genres: Genre[]
  onEdit: (genre: Genre) => void
  onDelete: (genre: Genre) => void
}) {
  const tree = buildGenreTree(genres)

  if (tree.length === 0) {
    return (
      <EmptyContainer>
        <EmptyText>No genres to display.</EmptyText>
      </EmptyContainer>
    )
  }

  return (
    <TreeContainer>
      {tree.map((node) => (
        <TreeNode
          key={node.publicId}
          node={node}
          depth={0}
          onEdit={onEdit}
          onDelete={onDelete}
        />
      ))}
    </TreeContainer>
  )
}
