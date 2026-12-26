package app.baander.diagnostics

import android.Manifest
import android.os.Build
import android.os.Bundle
import android.os.SystemClock
import android.util.Log
import androidx.activity.ComponentActivity
import androidx.activity.compose.setContent
import androidx.compose.foundation.border
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.safeDrawingPadding
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.text.BasicSecureTextField
import androidx.compose.foundation.text.BasicText
import androidx.compose.foundation.text.BasicTextField
import androidx.compose.foundation.text.input.TextFieldLineLimits
import androidx.compose.foundation.text.input.TextFieldState
import androidx.compose.foundation.text.input.clearText
import androidx.compose.foundation.text.input.rememberTextFieldState
import androidx.compose.foundation.text.selection.SelectionContainer
import androidx.compose.foundation.verticalScroll
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableLongStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.SolidColor
import androidx.compose.ui.res.colorResource
import androidx.compose.ui.text.TextStyle
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import app.baander.BaanderApplication
import app.baander.R
import app.baander.client.ClientFailure
import app.baander.platform.PlatformServices
import app.baander.platform.RunningClient
import kotlinx.coroutines.delay
import kotlinx.coroutines.flow.conflate
import kotlinx.coroutines.launch
import kotlinx.serialization.Serializable

/**
 * Signs in to a server and measures this device, without another tool. Its sign-in and entries are its own, apart from
 * those of the app.
 */
class DiagnosticsActivity : ComponentActivity() {
    private lateinit var running: RunningClient

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        running = RunningClient(this, PlatformServices(this, (application as BaanderApplication).http, folder = "diagnostics"))
        if (Build.VERSION.SDK_INT >= 37) requestPermissions(arrayOf(Manifest.permission.ACCESS_LOCAL_NETWORK), 0)
        setContent { Diagnostics(running, remember { Measurements(this, running) }) }
    }

    override fun onDestroy() {
        running.close()
        super.onDestroy()
    }
}

@Serializable
private data class Session(val signedIn: Boolean, val server: String = "", val account: Account? = null) {
    @Serializable
    data class Account(val email: String)
}

@Serializable
private data class Live(val status: String)

@Serializable
private data class Address(val address: String)

@Serializable
private data class Login(val email: String, val password: String, val secondFactor: String?)

@Composable
private fun Diagnostics(running: RunningClient, measurements: Measurements) {
    val scope = rememberCoroutineScope()
    var session by remember { mutableStateOf<Session?>(null) }
    var live by remember { mutableStateOf("") }
    var liveSince by remember { mutableLongStateOf(0) }
    var now by remember { mutableLongStateOf(0) }
    var isBusy by remember { mutableStateOf(false) }
    var lines by remember { mutableStateOf(emptyList<String>()) }
    val address = rememberTextFieldState()
    val email = rememberTextFieldState()
    val password = rememberTextFieldState()
    val code = rememberTextFieldState()

    fun work(task: suspend () -> List<String>) {
        if (isBusy) return
        isBusy = true
        scope.launch {
            lines = try {
                task()
            } catch (failure: ClientFailure) {
                listOf(failure.message)
            }
            lines.forEach { Log.i("Baander", it) }
            isBusy = false
        }
    }

    LaunchedEffect(running) { running.client.watch<Session>("session").conflate().collect { session = it } }
    LaunchedEffect(running) {
        running.client.watch<Live>("live").collect {
            live = it.status
            liveSince = SystemClock.elapsedRealtime()
        }
    }
    LaunchedEffect(Unit) {
        while (true) {
            now = SystemClock.elapsedRealtime()
            delay(1000)
        }
    }

    Column(
        Modifier.safeDrawingPadding().verticalScroll(rememberScrollState()).padding(24.dp),
        verticalArrangement = Arrangement.spacedBy(12.dp),
    ) {
        Line("${Build.MANUFACTURER} ${Build.MODEL}, Android ${Build.VERSION.RELEASE}")
        if (session?.signedIn == true) {
            Line("${session?.account?.email} at ${session?.server}")
            Line("Live connection: $live for ${((now - liveSince) / 1000).coerceAtLeast(0)} s")
            Button("Sign out") { work { running.client.perform("session.logout"); emptyList() } }
        } else {
            Field("Server", address)
            Field("Email", email)
            Field("Password", password, isSecret = true)
            Field("Second factor", code)
            Button("Sign in") {
                work {
                    running.client.perform("server.set", Address("${address.text}"))
                    running.client.perform("session.login", Login("${email.text}", "${password.text}", "${code.text}".ifEmpty { null }))
                    password.clearText()
                    emptyList()
                }
            }
        }
        Button("Measure") { work { measurements.all() } }
        if (isBusy) Line("Working…")
        SelectionContainer { Column(verticalArrangement = Arrangement.spacedBy(12.dp)) { lines.forEach { Line(it) } } }
    }
}

@Composable
private fun Line(text: String) = BasicText(text, style = style())

@Composable
private fun Button(text: String, press: () -> Unit) =
    BasicText(text, Modifier.border(1.dp, colorResource(R.color.foreground)).clickable(onClick = press).padding(16.dp), style())

@Composable
private fun Field(label: String, state: TextFieldState, isSecret: Boolean = false) = Column {
    Line(label)
    val shape = Modifier.fillMaxWidth().border(1.dp, colorResource(R.color.foreground)).padding(12.dp)
    val cursor = SolidColor(colorResource(R.color.foreground))
    if (isSecret) BasicSecureTextField(state, shape, textStyle = style(), cursorBrush = cursor)
    else BasicTextField(state, shape, textStyle = style(), lineLimits = TextFieldLineLimits.SingleLine, cursorBrush = cursor)
}

@Composable
private fun style() = TextStyle(color = colorResource(R.color.foreground), fontSize = 16.sp)
