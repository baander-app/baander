import { useEffect } from 'react'
import { useContextPanelStore, type SelectedItemType } from '@/features/layout/stores/context-panel-store'

/** Shows the item of a page in the details beside it while they are open, and leaves closed ones closed. */
export function useDetailsBeside(type: SelectedItemType, publicId: string) {
  useEffect(() => {
    const { isOpen, setSelectedItem } = useContextPanelStore.getState()
    if (isOpen) setSelectedItem({ type, publicId }, { focus: false })
  }, [type, publicId])
}
