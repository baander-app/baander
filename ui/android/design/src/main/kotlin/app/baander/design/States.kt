package app.baander.design

import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.defaultMinSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.runtime.Composable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.unit.dp

/** Stands where something is still loading, in its size. It holds still, because a pulse takes longer than any motion may. */
@Composable
fun Skeleton(modifier: Modifier = Modifier) {
    Box(
        modifier
            .fillMaxWidth()
            .defaultMinSize(minHeight = 56.dp)
            .background(BaanderTheme.colors.muted, RoundedCornerShape(Radius.Lg)),
    )
}

/** One line for a page or list that has nothing in it yet, with the action that changes that, if there is one. */
@Composable
fun EmptyState(text: String, modifier: Modifier = Modifier, action: String? = null, onAction: () -> Unit = {}) {
    Column(modifier) {
        Text(text, TextRole.Body, color = BaanderTheme.colors.mutedForeground)
        if (action != null) Button(action, onAction, Modifier.padding(top = 16.dp), role = TextRole.Body)
    }
}

/** Fills a page that could not be loaded: what happened, a way to try again and, with [otherAction], a way around it. */
@Composable
fun ErrorState(
    text: String,
    retry: String,
    onRetry: () -> Unit,
    modifier: Modifier = Modifier,
    otherAction: String? = null,
    onOtherAction: () -> Unit = {},
) {
    Column(modifier, horizontalAlignment = Alignment.CenterHorizontally) {
        Text(
            text,
            TextRole.Body,
            Modifier.widthIn(max = 280.dp).padding(bottom = 16.dp),
            BaanderTheme.colors.destructive,
            align = TextAlign.Center,
        )
        Button(retry, onRetry, icon = Lucide.RefreshCw, role = TextRole.Body)
        if (otherAction != null) Button(otherAction, onOtherAction, Modifier.padding(top = 8.dp), ButtonKind.Link)
    }
}
