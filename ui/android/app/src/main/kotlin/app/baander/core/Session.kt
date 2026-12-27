package app.baander.core

import kotlinx.serialization.Serializable

/** The state `session`: which server and account this device uses. */
@Serializable
data class Session(
    val server: String = "",
    val signedIn: Boolean = false,
    val account: Account? = null,
    val failure: Problem? = null,
)

@Serializable
data class Account(
    val id: String,
    val name: String = "",
    val email: String = "",
    val awaitsVerification: Boolean = false,
    val pendingEmail: String = "",
)

/** Why something is not as a person expects, in words for them. */
@Serializable
data class Problem(val message: String, val code: String = "")

/** A state that is read from the server. */
@Serializable
data class Read<Value>(
    val value: Value? = null,
    val loading: Boolean = false,
    val failure: Problem? = null,
)

/** A list that is read from the server. */
@Serializable
data class Rows<Row>(
    val rows: List<Row> = emptyList(),
    val loading: Boolean = false,
    val failure: Problem? = null,
)
