package app.baander.core

import androidx.compose.runtime.snapshots.Snapshot
import app.baander.FakeCore
import app.baander.SampleLibrary
import kotlinx.coroutines.ExperimentalCoroutinesApi
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.launch
import kotlinx.coroutines.test.TestScope
import kotlinx.coroutines.test.runCurrent
import kotlinx.coroutines.test.runTest
import kotlinx.serialization.json.jsonPrimitive
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

private const val SONGS = 10_000

@OptIn(ExperimentalCoroutinesApi::class)
class LongListTest {
    private val core = FakeCore()
    private val visible = MutableStateFlow(0..0)

    /** Songs by title, whose parts the server finds by a mark. */
    private fun serveSongs(prefix: String = "song") = core.serve("library.songs") { asked ->
        val first = asked["cursor"]?.jsonPrimitive?.content?.toInt() ?: 0
        val rows = (first until minOf(first + 100, SONGS)).map { """{"publicId":"$prefix $it"}""" }
        SampleLibrary.list(rows, SONGS, """{"next_cursor":${if (first + 100 < SONGS) "\"${first + 100}\"" else "null"}}""")
    }

    private fun TestScope.settle() {
        // A snapshot tells of its changes when a frame would begin.
        repeat(400) {
            Snapshot.sendApplyNotifications()
            runCurrent()
        }
    }

    @Test
    fun tenThousandSongsAreScrolledToTheirEndWithoutKeepingThemAll() = runTest {
        serveSongs()
        val songs = LongList(core, "library.songs", by = PartsBy.Cursor)
        val following = launch { songs.follow(visible) }
        settle()
        assertEquals(SONGS, songs.total)
        var most = 0
        for (first in 0 until SONGS step 50) {
            visible.value = first..minOf(first + 12, SONGS - 1)
            settle()
            assertEquals("song $first", songs[first]?.id)
            most = maxOf(most, songs.kept)
            assertTrue(core.following.size <= 3)
        }
        assertTrue("$most rows were kept", most <= 300)
        assertNull(songs[0])
        following.cancel()
        settle()
        assertEquals(emptyList<String>(), core.following)
        assertTrue(songs.kept > 0)
    }

    @Test
    fun aJumpFindsItsPlaceThroughThePartsInBetween() = runTest {
        serveSongs()
        val songs = LongList(core, "library.songs", by = PartsBy.Cursor)
        val following = launch { songs.follow(visible) }
        settle()
        visible.value = 9_990..9_999
        settle()
        assertEquals("song 9999", songs[9_999]?.id)
        assertTrue(songs.kept <= 200)
        following.cancel()
    }

    @Test
    fun aChangeOnTheServerReachesTheRowsThatAreSeen() = runTest {
        serveSongs()
        val songs = LongList(core, "library.songs", by = PartsBy.Cursor)
        val following = launch { songs.follow(visible) }
        settle()
        serveSongs("new")
        core.changed()
        settle()
        assertEquals("new 5", songs[5]?.id)
        following.cancel()
    }

    @Test
    fun aPartThatFailsLeavesTheOthersAndIsReadAgain() = runTest {
        var fails = true
        core.serve("library.albums") { asked ->
            val page = asked["page"]?.jsonPrimitive?.content?.toInt() ?: 1
            if (page == 2 && fails) """{"failure":{"message":"Could not load albums.","code":"server_error"}}"""
            else SampleLibrary.list((0 until 100).map { """{"publicId":"album ${(page - 1) * 100 + it}"}""" }, 1000)
        }
        val albums = LongList(core, "library.albums")
        val following = launch { albums.follow(visible) }
        settle()
        visible.value = 80..95
        settle()
        assertEquals("Could not load albums.", albums.problem?.message)
        assertEquals("album 90", albums[90]?.id)
        fails = false
        albums.retry()
        settle()
        assertNull(albums.problem)
        assertEquals("album 101", albums[101]?.id)
        following.cancel()
    }

    @Test
    fun theSongsAroundOneArePlayedWithIt() = runTest {
        serveSongs()
        val songs = LongList(core, "library.songs", by = PartsBy.Cursor)
        val following = launch { songs.follow(visible) }
        settle()
        visible.value = 240..252
        settle()
        val (place, around) = songs.around(245)
        assertEquals("song 245", around[place].id)
        assertEquals("song 100", around.first().id)
        following.cancel()
    }
}
