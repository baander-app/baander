# The native library finds these classes, their methods and the types in their signatures by name.
-keep class app.baander.client.Native { native <methods>; }
-keep class app.baander.client.Argon2 { native <methods>; }
-keep,includedescriptorclasses class app.baander.client.Callbacks { public <methods>; }
-keep class app.baander.client.SampleSource { public <methods>; }
