cmake_minimum_required(VERSION 3.20)
project(xephyguard_agent VERSION 0.1.0 LANGUAGES CXX)

set(CMAKE_CXX_STANDARD 20)
set(CMAKE_CXX_STANDARD_REQUIRED ON)
set(CMAKE_CXX_EXTENSIONS OFF)
set(CMAKE_EXPORT_COMPILE_COMMANDS ON)
if(NOT CMAKE_BUILD_TYPE AND NOT CMAKE_CONFIGURATION_TYPES)
  set(CMAKE_BUILD_TYPE RelWithDebInfo CACHE STRING "" FORCE)
endif()

# Windows: link the C/C++ runtime statically when the vcpkg triplet is static (x64-windows-static, as the
# installer README says). OpenSSL and SQLite from that triplet are built with /MT; linking them into /MD code
# puts two C runtimes in one process, and the .exe would need the VC++ redistributable, which lab PCs may lack.
if(MSVC AND VCPKG_TARGET_TRIPLET MATCHES "-static$")
  set(CMAKE_MSVC_RUNTIME_LIBRARY "MultiThreaded$<$<CONFIG:Debug>:Debug>")
endif()

option(XG_BUILD_TESTS "Build unit tests" ON)
option(XG_WITH_X11 "Build X11 window/clipboard/indicator support into the Linux helper" ON)

set(XG_SANITIZE "" CACHE STRING "Sanitizers for GCC/Clang builds: empty, address,undefined, or thread")
if(XG_SANITIZE AND NOT MSVC)
  if(XG_SANITIZE STREQUAL "thread" OR XG_SANITIZE STREQUAL "address,undefined" OR XG_SANITIZE STREQUAL "address"
     OR XG_SANITIZE STREQUAL "undefined")
    add_compile_options(-fsanitize=${XG_SANITIZE} -fno-omit-frame-pointer)
    add_link_options(-fsanitize=${XG_SANITIZE})
  else()
    message(FATAL_ERROR "XG_SANITIZE must be address,undefined or thread (got '${XG_SANITIZE}')")
  endif()
endif()

include(cmake/Dependencies.cmake)

if(MSVC)
  add_compile_options(/W4 /permissive- /utf-8)
else()
  add_compile_options(-Wall -Wextra -Wpedantic -Wshadow -Wno-missing-field-initializers)
endif()

# ---------------------------------------------------------------- core library
file(GLOB XG_CORE_SOURCES CONFIGURE_DEPENDS core/src/*.cpp)
add_library(xg_core STATIC ${XG_CORE_SOURCES})
target_include_directories(xg_core PUBLIC core/include)
target_link_libraries(xg_core PUBLIC nlohmann_json::nlohmann_json tomlplusplus::tomlplusplus
                                     OpenSSL::SSL OpenSSL::Crypto SQLite::SQLite3 Threads::Threads)
target_compile_definitions(xg_core PUBLIC XG_VERSION="${PROJECT_VERSION}")
if(WIN32)
  target_link_libraries(xg_core PUBLIC ws2_32 crypt32 advapi32)
  target_compile_definitions(xg_core PUBLIC WIN32_LEAN_AND_MEAN NOMINMAX _WIN32_WINNT=0x0A00)
endif()

# ------------------------------------------------------------ platform adapters
if(WIN32)
  file(GLOB XG_PLATFORM_SOURCES CONFIGURE_DEPENDS platform/windows/*.cpp)
  add_library(xg_platform STATIC ${XG_PLATFORM_SOURCES})
  target_link_libraries(xg_platform PUBLIC xg_core iphlpapi wtsapi32 userenv advapi32 shell32 user32 ole32 oleaut32 setupapi cfgmgr32 psapi dnsapi)
  target_include_directories(xg_platform PUBLIC platform/windows)
else()
  file(GLOB XG_PLATFORM_SOURCES CONFIGURE_DEPENDS platform/linux/*.cpp)
  add_library(xg_platform STATIC ${XG_PLATFORM_SOURCES})
  target_link_libraries(xg_platform PUBLIC xg_core)
  target_include_directories(xg_platform PUBLIC platform/linux)
  if(XG_WITH_X11)
    find_package(X11 QUIET)
    if(X11_FOUND AND X11_Xfixes_FOUND)
      target_link_libraries(xg_platform PUBLIC X11::X11 X11::Xfixes)
      target_compile_definitions(xg_platform PUBLIC XG_HAVE_X11=1)
    endif()
  endif()
endif()

# ----------------------------------------------------------------- screen streaming
# xephyguard-screen reads XG_SANITIZE as a boolean and then adds address,undefined. In a thread build that
# would mix ASan into TSAN; it already inherits -fsanitize=thread from this directory, so hide the option.
set(_xg_sanitize "${XG_SANITIZE}")
if(XG_SANITIZE STREQUAL "thread")
    set(XG_SANITIZE OFF)
endif()
add_subdirectory(${CMAKE_CURRENT_SOURCE_DIR}/../misc/xephyguard-screen ${CMAKE_CURRENT_BINARY_DIR}/xephyguard-screen EXCLUDE_FROM_ALL)
set(XG_SANITIZE "${_xg_sanitize}")

# ----------------------------------------------------------------- executables
if(WIN32)
  set(XG_AGENT_RC packaging/windows/xephyguard-agent.rc)
  set(XG_HELPER_RC packaging/windows/xephyguard-helper.rc)
  if(MSVC)
    list(APPEND XG_HELPER_RC packaging/windows/xephyguard-helper.manifest)
  endif()
else()
  set(XG_AGENT_RC "")
  set(XG_HELPER_RC "")
endif()

add_executable(xephyguard-agent apps/agent_main.cpp ${XG_AGENT_RC})
target_link_libraries(xephyguard-agent PRIVATE xg_platform)
add_executable(xephyguard-helper apps/helper_main.cpp apps/screen_streamer.cpp ${XG_HELPER_RC})
target_link_libraries(xephyguard-helper PRIVATE xg_platform xgcore)
if(WIN32)
  target_link_libraries(xephyguard-helper PRIVATE d3d11 dxgi gdi32)
  set_target_properties(xephyguard-helper PROPERTIES WIN32_EXECUTABLE ON)
  if(MSVC)
    target_compile_definitions(xephyguard-helper PRIVATE XG_MSVC_MANIFEST=1)
  endif()
endif()

# ----------------------------------------------------------------------- tests
if(XG_BUILD_TESTS)
  enable_testing()
  file(GLOB XG_TEST_SOURCES CONFIGURE_DEPENDS tests/*.cpp)
  add_executable(xg_tests ${XG_TEST_SOURCES})
  # apps/screen_streamer.cpp is tested with the fake capture from xephyguard-screen.
  target_sources(xg_tests PRIVATE apps/screen_streamer.cpp)
  target_include_directories(xg_tests PRIVATE apps)
  target_link_libraries(xg_tests PRIVATE xg_platform xgcore Catch2::Catch2WithMain)
  target_compile_definitions(xg_tests PRIVATE XG_DATA_DIR="${CMAKE_CURRENT_SOURCE_DIR}/../data")
  include(Catch)
  catch_discover_tests(xg_tests)
endif()

include(packaging/linux/CPackConfig.cmake OPTIONAL)
